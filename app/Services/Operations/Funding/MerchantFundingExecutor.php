<?php
namespace App\Services\Operations\Funding;

use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\Balances\MerchantPayoutReservations;
use App\Services\Operations\Fees\MerchantFeeLiabilities;
use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\OutgoingReconciliationService;
use App\Services\Operations\Sweep\MerchantSweepGateway;
use App\Services\Operations\Sweep\MerchantSweepQuoteProvider;
use App\Services\Operations\WalletBalanceSnapshot;
use App\Services\Operations\TransferForm;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** One signed identity, one committed broadcast claim, never resend an ambiguous transfer. */
final class MerchantFundingExecutor
{
    public const SOURCE='merchant_funding';
    public const SIGNING='funding_signing';
    public const SIGNED='funding_signed';
    public const UNKNOWN='funding_unknown';
    public const SUBMITTED='funding_submitted';

    public function __construct(private MerchantSweepGateway $gateway,private MerchantSweepQuoteProvider $quotes,
        private OutgoingReconciliationService $evidence,private MerchantFundingRequests $requests) {}

    private function request(string $id,bool $lock=false): ?object
    {
        return DB::table('merchant_funding_requests')->where('id',$id)->when($lock,fn($q)=>$q->lockForUpdate())->first();
    }

    private function transfer(string $id,bool $lock=false): ?object
    {
        return DB::table('merchant_funding_transfers as t')->join('outgoing_transfer_attempts as o','o.id','=','t.id')
            ->where('t.funding_request_id',$id)->when($lock,fn($q)=>$q->lockForUpdate())
            ->first(['o.*','t.funding_request_id','t.amount_units','t.max_fee_units','t.signed_payload','t.signed_at','t.broadcast_claimed_at','t.finalized_at']);
    }

    private function intent(object $r,string $fee): array
    {
        $decimals=MerchantBalancePolicy::assets($r->network)[$r->asset]??throw new RuntimeException('Invalid funding asset.');
        $amount=WalletBalanceSnapshot::decimal($r->amount_units,$decimals);
        TransferForm::validate($r->network,$r->asset,$amount,$r->payout_address);
        return ['network'=>$r->network,'asset'=>$r->asset,'sender'=>$r->main_address,'recipient'=>$r->payout_address,
            'amount'=>$amount,'maxFeeUnits'=>OutgoingPreflight::integer($fee)];
    }

    private function fingerprint(object $r,array $intent): string
    {
        return hash('sha256',json_encode([$r->id,(string)$r->merchant_id,(string)$r->main_wallet_id,(string)$r->payout_wallet_id,
            $r->kind,$r->request_key,(string)$r->policy_id,(string)$r->policy_revision,$intent],JSON_THROW_ON_ERROR));
    }

    private function matches(object $r,object $t): bool
    {
        return $r->state==='paying' && (int)$r->active_wallet_id===(int)$r->main_wallet_id && $t->source===self::SOURCE
            && $t->wallet_type==='merchant_wallet' && $t->user_id===null && $t->merchant_transaction_id===null
            && (int)$t->merchant_id===(int)$r->merchant_id && (int)$t->wallet_id===(int)$r->main_wallet_id
            && $t->network===$r->network && $t->asset===$r->asset && $t->sender===$r->main_address
            && $t->recipient===$r->payout_address && $t->amount_units===$r->amount_units
            && $t->active_sender===MerchantFundingPolicy::lockKey($r)
            && hash_equals($t->request_hash,$this->fingerprint($r,$this->intent($r,$t->max_fee_units)));
    }

    private function review(object $r): string
    {
        MerchantFundingRequests::finish($r,'review');
        return 'review';
    }

    private function quote(object $r): array
    {
        $i=$this->intent($r,'1');
        $q=$this->quotes->quote($i['network'],$i['asset'],$i['sender'],$i['recipient'],$i['amount']);
        if (($q['asset']??null)!==$r->asset || ($q['native']??null)!==MerchantBalancePolicy::native($r->network)
            || OutgoingPreflight::integer($q['amount_units']??null)!==$r->amount_units
            || OutgoingPreflight::integer($q['fee_units']??null)==='0') throw new RuntimeException('Funding quote mismatch.');
        $q['asset_units']=OutgoingPreflight::integer($q['asset_units']??null);
        $q['native_units']=OutgoingPreflight::integer($q['native_units']??null);
        $q['fee_units']=OutgoingPreflight::integer($q['fee_units']);
        if ($q['asset']===$q['native'] && $q['asset_units']!==$q['native_units']) throw new RuntimeException('Funding quote mismatch.');
        return $q;
    }

    private function reserve(object $wallet,object $r,array $q,?string $cap=null): void
    {
        if ($cap!==null) {
            if (!OutgoingPreflight::sufficient($cap,$q['fee_units'])) throw new RuntimeException('Fee quote exceeds signed cap.');
            $q['fee_units']=$cap;
        }
        MerchantPayoutReservations::guardWallet($wallet);
        MerchantFeeLiabilities::assertFunds($wallet,$r->asset,$q);
    }

    private function wallets(object $r): array
    {
        $wallets=MerchantFundingPolicy::wallets((int)$r->merchant_id,$r->network);
        if (!MerchantFundingPolicy::identity($r,$wallets)) throw new RuntimeException('Funding wallet identity changed.');
        return $wallets;
    }

    private function fence(object $r,?string $own=null): string
    {
        return DB::transaction(function () use ($r,$own) {
            [$main]=$this->wallets($r);
            return MerchantFundingPolicy::fence($main,$own);
        },3);
    }

    private function claim(object $r): string
    {
        if ($r->kind==='auto') {
            $stale=DB::transaction(function () use ($r) {
                $this->wallets($r);
                $current=$this->request($r->id,true);
                if (!$current || $current->state!=='planned') return 'retry';
                if (!MerchantFundingRequests::currentPolicy($current)) { MerchantFundingRequests::finish($current,'cancelled'); return 'done'; }
                if (Carbon::parse($current->updated_at)->lte(now()->subSeconds(120))) {
                    MerchantFundingRequests::finish($current,'checking',['amount_units'=>null]);
                    return 'retry';
                }
                return null;
            },3);
            if ($stale!==null) return $stale;
        }
        $fence=$this->fence($r);
        $start=now();
        $q=$this->quote($r);
        return DB::transaction(function () use ($r,$fence,$start,$q) {
            [$main,$payout]=$this->wallets($r);
            $current=$this->request($r->id,true);
            if (!$current || $current->state!=='planned') return 'retry';
            if ($current->kind==='auto' && !MerchantFundingRequests::currentPolicy($current)) { MerchantFundingRequests::finish($current,'cancelled'); return 'done'; }
            if (!MerchantFundingPolicy::identity($current,[$main,$payout]) || (int)$current->active_wallet_id!==(int)$main->id
                || $this->intent($current,'1')!==$this->intent($r,'1') || $this->transfer($r->id,true)) return $this->review($current);
            if ($current->kind==='auto' && Carbon::parse($current->updated_at)->lte(now()->subSeconds(120))) {
                MerchantFundingRequests::finish($current,'checking',['amount_units'=>null]); return 'retry';
            }
            if ($start->lte(now()->subSeconds(60)) || MerchantFundingPolicy::fence($main)!==$fence) return 'retry';
            $this->reserve($main,$current,$q);
            $fee=$q['fee_units']; $i=$this->intent($current,$fee); $id=(string)Str::uuid();
            DB::table('outgoing_transfer_attempts')->insert(['id'=>$id,'user_id'=>null,'source'=>self::SOURCE,
                'merchant_id'=>$current->merchant_id,'merchant_transaction_id'=>null,'wallet_type'=>'merchant_wallet',
                'wallet_id'=>$current->main_wallet_id,'network'=>$current->network,'sender'=>$current->main_address,
                'recipient'=>$current->payout_address,'asset'=>$current->asset,'amount'=>$i['amount'],
                'request_hash'=>$this->fingerprint($current,$i),'status'=>self::SIGNING,'active_sender'=>MerchantFundingPolicy::lockKey($current),
                'created_at'=>now(),'updated_at'=>now()]);
            DB::table('merchant_funding_transfers')->insert(['id'=>$id,'funding_request_id'=>$current->id,'amount_units'=>$current->amount_units,
                'max_fee_units'=>$fee,'created_at'=>now(),'updated_at'=>now()]);
            MerchantFundingRequests::finish($current,'paying');
            return 'retry';
        },3);
    }

    private function validHash(string $network,mixed $hash): bool
    {
        return is_string($hash) && preg_match($network==='ethereum'?'/^0x[a-f0-9]{64}$/D':'/^[a-f0-9]{64}$/D',$hash)===1;
    }

    private function validPayload(string $network,mixed $unsigned,mixed $signature): bool
    {
        if (!is_string($unsigned)||!is_string($signature)||strlen($unsigned)>8192) return false;
        return $network==='ethereum'?preg_match('/^0x(?:[a-fA-F0-9]{2})+$/D',$unsigned)===1 && preg_match('/^0x[a-fA-F0-9]{130}$/D',$signature)===1
            :preg_match('/^(?:[a-fA-F0-9]{2})+$/D',$unsigned)===1 && preg_match('/^[a-fA-F0-9]{130}$/D',$signature)===1;
    }

    private function sign(object $r,object $row): string
    {
        $start=now(); $fence=$this->fence($r,$row->id); $q=$this->quote($r);
        $key=DB::transaction(function () use ($r,$row,$q,$start,$fence) {
            [$main,$payout]=$this->wallets($r);
            $current=$this->request($r->id,true); $t=$this->transfer($r->id,true);
            if (!$current || !$t || $t->id!==$row->id || $t->status!==self::SIGNING || $t->tx_hash!==null || $t->signed_payload!==null) return null;
            if (!MerchantFundingPolicy::identity($current,[$main,$payout]) || !$this->matches($current,$t)) { $this->review($current); return null; }
            if ($start->lte(now()->subSeconds(60)) || MerchantFundingPolicy::fence($main,$row->id)!==$fence) return null;
            $this->reserve($main,$current,$q,$t->max_fee_units);
            return DB::table('merchant_wallets')->where('id',$main->id)->value('private_key');
        },3);
        if (!is_string($key)||$key==='') return 'retry';
        $i=$this->intent($r,$row->max_fee_units); $signed=$this->gateway->sign($i,$key); unset($key);
        $unsigned=$signed['unsigned']??null; $signature=$signed['signature']??null; $hash=$signed['hash']??null;
        if (!$this->validPayload($r->network,$unsigned,$signature)||!$this->validHash($r->network,$hash)) return 'retry';
        $v=$this->gateway->verify($i,$unsigned,$signature);
        if (($v['verified']??null)!==true || ($v['hash']??null)!==$hash) return 'retry';
        $payload=Crypt::encryptString(json_encode(compact('unsigned','signature'),JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($r,$row,$hash,$payload) {
            $wallets=$this->wallets($r); $current=$this->request($r->id,true); $t=$this->transfer($r->id,true);
            if (!$current || !$t || $t->id!==$row->id || $t->status!==self::SIGNING || $t->tx_hash!==null || $t->signed_payload!==null) return 'retry';
            if (!MerchantFundingPolicy::identity($current,$wallets)||!$this->matches($current,$t)) return $this->review($current);
            DB::table('merchant_funding_transfers')->where('id',$t->id)->update(['signed_payload'=>$payload,'signed_at'=>now(),'updated_at'=>now()]);
            DB::table('outgoing_transfer_attempts')->where('id',$t->id)->update(['tx_hash'=>$hash,'status'=>self::SIGNED,'updated_at'=>now()]);
            return 'retry';
        },3);
    }

    private function broadcast(object $r,object $row): string
    {
        if (config('merchant_processing.funding_broadcast')!==true) return 'retry';
        $start=now(); $fence=$this->fence($r,$row->id); $q=$this->quote($r);
        $claim=DB::transaction(function () use ($r,$row,$start,$fence,$q) {
            [$main,$payout]=$this->wallets($r); $current=$this->request($r->id,true); $t=$this->transfer($r->id,true);
            if (!$current || !$t || $t->id!==$row->id || $t->status!==self::SIGNED || $t->broadcast_claimed_at!==null) return null;
            if (!MerchantFundingPolicy::identity($current,[$main,$payout]) || !$this->matches($current,$t) || !$this->validHash($t->network,$t->tx_hash)
                || !$t->signed_payload || !$t->signed_at || Carbon::parse($t->signed_at)->lte(now()->subSeconds(60))) { $this->review($current); return null; }
            if ($start->lte(now()->subSeconds(60)) || MerchantFundingPolicy::fence($main,$row->id)!==$fence) return null;
            $this->reserve($main,$current,$q,$t->max_fee_units);
            try { $p=json_decode(Crypt::decryptString($t->signed_payload),true,512,JSON_THROW_ON_ERROR); }
            catch (Throwable) { $this->review($current); return null; }
            if (!$this->validPayload($t->network,$p['unsigned']??null,$p['signature']??null)) { $this->review($current); return null; }
            DB::table('merchant_funding_transfers')->where('id',$t->id)->update(['broadcast_claimed_at'=>now(),'updated_at'=>now()]);
            DB::table('outgoing_transfer_attempts')->where('id',$t->id)->update(['status'=>self::UNKNOWN,'updated_at'=>now()]);
            return [$t,$p,$this->intent($current,$t->max_fee_units)];
        },3);
        if (!$claim) return 'retry';
        [$t,$p,$i]=$claim;
        try {
            $result=$this->gateway->broadcastFunding($i,$p['unsigned'],$p['signature'],$t->tx_hash);
            if (($result['hash']??null)===$t->tx_hash && ($result['status']??null)==='submitted')
                DB::table('outgoing_transfer_attempts')->where('id',$t->id)->where('status',self::UNKNOWN)->where('tx_hash',$t->tx_hash)
                    ->update(['status'=>self::SUBMITTED,'updated_at'=>now()]);
        } catch (Throwable) { /* Persisted unknown, no retry of broadcast. */ }
        return 'retry';
    }

    private function reconcile(object $r,object $row): string
    {
        if (!$row->broadcast_claimed_at || !$this->validHash($row->network,$row->tx_hash)) return 'review';
        $check=clone $row; $check->amount=$this->intent($r,$row->max_fee_units)['amount'];
        $proof=$this->evidence->finalizedAccountingEvidence($check);
        if (!$proof || !in_array($proof['status']??null,['confirmed','failed'],true) || !is_int($proof['block_number']??null)
            || $proof['block_number']<1 || !is_string($proof['block_hash']??null) || !preg_match('/^[a-f0-9]{64}$/D',$proof['block_hash']) || !OutgoingPreflight::sufficient($row->max_fee_units,OutgoingPreflight::integer($proof['fee_units']??null))) return 'retry';
        return DB::transaction(function () use ($r,$row,$proof) {
            $wallets=$this->wallets($r); $current=$this->request($r->id,true); $t=$this->transfer($r->id,true);
            if (!$current || !$t || $t->id!==$row->id || $t->tx_hash!==$row->tx_hash || !$t->broadcast_claimed_at
                || !in_array($t->status,[self::UNKNOWN,self::SUBMITTED],true)) return 'retry';
            if (!MerchantFundingPolicy::identity($current,$wallets)||!$this->matches($current,$t)) return $this->review($current);
            DB::table('outgoing_transfer_attempts')->where('id',$t->id)->update(['status'=>$proof['status'],'active_sender'=>null,'updated_at'=>now()]);
            DB::table('merchant_funding_transfers')->where('id',$t->id)->update(['finalized_at'=>now(),'signed_payload'=>null,'updated_at'=>now()]);
            // A failed automatic transfer needs explicit review, never an endless automatic fee burn.
            MerchantFundingRequests::finish($current,$proof['status']==='failed'?'review':'confirmed',['finalized_block'=>$proof['block_number']]);
            return $proof['status']==='confirmed'?'done':'review';
        },3);
    }

    public function process(string $id): string
    {
        if (!MerchantFundingPolicy::enabled() || DB::transactionLevel()!==0) return 'retry';
        $r=$this->request($id);
        if (!$r || $r->state==='review') return 'review';
        if (in_array($r->state,['confirmed','cancelled','not_needed'],true)) return 'done';
        if ($r->state==='checking') return $this->requests->check($r);
        if ($r->state==='paying' && ($row=$this->transfer($id)) && in_array($row->status,[self::UNKNOWN,self::SUBMITTED],true))
            return $this->reconcile($r,$row);
        if (!MerchantFundingPolicy::executionEnabled()) return 'retry';
        if ($r->state==='planned') return $this->claim($r);
        if ($r->state!=='paying' || !($row=$this->transfer($id))) return 'review';
        return match($row->status) {
            self::SIGNING=>$this->sign($r,$row),
            self::SIGNED=>$this->broadcast($r,$row),
            default=>'review',
        };
    }
}
