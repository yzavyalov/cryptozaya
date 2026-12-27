<?php
namespace App\Services\Operations\Payouts;

use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\Balances\MerchantPayoutReservations;
use App\Services\Operations\Ledger\MerchantLedgerMovements;
use App\Services\Operations\Ledger\MerchantLedgerPayoutSettlement;
use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\OutgoingReconciliationService;
use App\Services\Operations\Sweep\ExactUnits;
use App\Services\Operations\Sweep\MerchantSweepGateway;
use App\Services\Operations\Sweep\MerchantSweepQuoteProvider;
use App\Services\Operations\TransferEvidence;
use App\Services\Operations\TransferForm;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** One durable reservation, one sender lock, one committed broadcast claim. */
final class MerchantPayoutExecutor
{
    public const SOURCE='merchant_payout';
    public const SIGNING='payout_signing';
    public const SIGNED='payout_signed';
    public const UNKNOWN='payout_unknown';
    public const SUBMITTED='payout_submitted';

    public function __construct(private MerchantPayoutReservations $reservations, private MerchantLedgerPayoutSettlement $settlement,
        private MerchantSweepGateway $gateway,private MerchantSweepQuoteProvider $quotes,
        private OutgoingReconciliationService $evidence,private MerchantLedgerMovements $ledger) {}

    private function request(string $id,bool $lock=false): ?object
    {
        return DB::table('merchant_payout_requests')->where('id',$id)->when($lock,fn($q)=>$q->lockForUpdate())->first();
    }

    private function journal(string $id,bool $lock=false): ?object
    {
        return DB::table('outgoing_transfer_attempts')->where('id',$id)->when($lock,fn($q)=>$q->lockForUpdate())->first();
    }

    private function hold(object $r,bool $lock=false): ?object
    {
        return $r->reservation_id===null?null:DB::table('merchant_payout_reservations')->where('id',$r->reservation_id)
            ->when($lock,fn($q)=>$q->lockForUpdate())->first();
    }

    private function intent(object $r,string $fee): array
    {
        $amount=MerchantPayoutRequests::amount($r);
        TransferForm::validate($r->network,$r->asset,$amount,$r->recipient);
        return ['network'=>$r->network,'asset'=>$r->asset,'sender'=>$r->sender,'recipient'=>$r->recipient,'amount'=>$amount,
            'maxFeeUnits'=>OutgoingPreflight::integer($fee)];
    }

    private function wallet(object $r): object
    {
        $w=MerchantPayoutPolicy::wallet((int)$r->merchant_id,(int)$r->wallet_id);
        if (!MerchantPayoutPolicy::matches($r,$w)) throw new RuntimeException('Payout wallet identity changed.');
        return $w;
    }

    private function sameRequest(object $a,object $b): bool
    {
        foreach (['id','merchant_id','wallet_id','merchant_transaction_id','network','asset','sender','recipient','amount_units',
            'currency_id','external_transaction_id','external_user_id','request_key','request_hash','reservation_id','max_fee_units'] as $field)
            if ((string)$a->$field!==(string)$b->$field) return false;
        return true;
    }

    private function sameJournal(object $a,object $b): bool
    {
        foreach (['id','merchant_id','wallet_id','merchant_transaction_id','wallet_type','source','network','asset','sender','recipient',
            'amount','request_hash','merchant_request_key','tx_hash','active_sender'] as $field)
            if ((string)$a->$field!==(string)$b->$field) return false;
        return true;
    }

    /** Includes the exact hold fingerprint from 05A and the separately persisted external request identity. */
    private function holdMatches(object $r,object $h,object $w): bool
    {
        $fields=['merchant_id'=>(int)$w->merchant_id,'wallet_id'=>(int)$w->id,'network'=>$w->network,'sender'=>$w->address,
            'recipient'=>$r->recipient,'asset'=>$r->asset,'amount_units'=>$r->amount_units,'native_asset'=>MerchantBalancePolicy::native($w->network)];
        foreach ($fields as $key=>$value) if ((string)$h->$key!==(string)$value) return false;
        return MerchantPayoutPolicy::matches($r,$w)
            && hash_equals($h->request_key,hash('sha256',MerchantPayoutRequests::reservationKey($r->id)))
            && hash_equals($h->request_hash,hash('sha256',json_encode($fields,JSON_THROW_ON_ERROR)))
            && OutgoingPreflight::integer($h->network_fee_units)!=='0';
    }

    private function matches(object $r,object $j,object $h,object $w): bool
    {
        return $r->state==='paying' && $r->reservation_id===$h->id && $h->state==='attached' && $h->outgoing_transfer_id===$r->id
            && $r->max_fee_units===$h->network_fee_units && $this->holdMatches($r,$h,$w) && $j->id===$r->id && $j->source===self::SOURCE && $j->wallet_type==='merchant_wallet'
            && $j->user_id===null && (int)$j->merchant_id===(int)$r->merchant_id && (int)$j->wallet_id===(int)$r->wallet_id
            && (int)$j->merchant_transaction_id===(int)$r->merchant_transaction_id && $j->merchant_request_key===$r->request_key
            && $j->network===$r->network && $j->asset===$r->asset && $j->sender===$r->sender && $j->recipient===$r->recipient
            && (is_string($j->amount)||is_int($j->amount)) && TransferEvidence::units((string)$j->amount,MerchantBalancePolicy::assets($r->network)[$r->asset])===$r->amount_units
            && $j->active_sender===MerchantPayoutPolicy::lockKey($r) && hash_equals($j->request_hash,$h->request_hash);
    }

    private function review(object $r, string $code): string
    {
        // Never discard an existing sender lock/hold or expose a fabricated terminal failure.
        DB::table('merchant_payout_requests')->where('id',$r->id)->update(['state'=>'review','failure_code'=>$code,'updated_at'=>now()]);
        return 'review';
    }

    /** Reservation creation and journal attachment share a transaction; no orphan hold on crash. */
    private function claim(object $seed): string
    {
        // Check the external intent before a read-only chain call.
        $ready=DB::transaction(function () use ($seed) {
            $w=$this->wallet($seed);
            $r=$this->request($seed->id,true);
            if (!$r || $r->state!=='queued') return false;
            if (!MerchantPayoutPolicy::matches($r,$w) || !$this->sameRequest($r,$seed)
                || $r->reservation_id!==null || $this->journal($r->id,true)) throw new RuntimeException('Queued payout identity changed.');
            MerchantPayoutRequests::transaction($r);
            return true;
        },3);
        if (!$ready) return 'retry';
        try {
            $this->reservations->reserve((int)$seed->merchant_id,(int)$seed->wallet_id,MerchantPayoutRequests::reservationKey($seed->id),
                $seed->asset,MerchantPayoutRequests::amount($seed),$seed->recipient,function (object $hold,object $w) use ($seed) {
                    $r=$this->request($seed->id,true);
                    if (!$r) throw new RuntimeException('Payout disappeared.');
                    if ($r->state!=='queued') {
                        // A competing worker may have committed the same claim.
                        if ($r->reservation_id===$hold->id && $hold->outgoing_transfer_id===$r->id) return;
                        throw new RuntimeException('Payout claim changed.');
                    }
                    if (!MerchantPayoutPolicy::executionEnabled() || !$this->sameRequest($r,$seed)
                        || !$this->holdMatches($r,$hold,$w) || $hold->state!=='held' || $hold->outgoing_transfer_id!==null
                        || $r->reservation_id!==null || $this->journal($r->id,true)) throw new RuntimeException('Payout hold identity mismatch.');
                    $this->wallet($r);
                    MerchantPayoutRequests::transaction($r);
                    MerchantPayoutPolicy::fence($w);
                    DB::table('outgoing_transfer_attempts')->insert(['id'=>$r->id,'user_id'=>null,'source'=>self::SOURCE,
                        'merchant_id'=>$r->merchant_id,'merchant_transaction_id'=>$r->merchant_transaction_id,'merchant_request_key'=>$r->request_key,
                        'wallet_type'=>'merchant_wallet','wallet_id'=>$r->wallet_id,'network'=>$r->network,'sender'=>$r->sender,'recipient'=>$r->recipient,
                        'asset'=>$r->asset,'amount'=>MerchantPayoutRequests::amount($r),'request_hash'=>$hold->request_hash,
                        'status'=>self::SIGNING,'active_sender'=>MerchantPayoutPolicy::lockKey($r),'created_at'=>now(),'updated_at'=>now()]);
                    $this->settlement->attach((int)$r->merchant_id,$hold->id,$r->id);
                    DB::table('merchant_payout_requests')->where('id',$r->id)->update(['state'=>'paying','reservation_id'=>$hold->id,'max_fee_units'=>$hold->network_fee_units,'updated_at'=>now()]);
                });
        } catch (MerchantPayoutInsufficientFunds) {
            return DB::transaction(function () use ($seed) {
                $w=$this->wallet($seed); $r=$this->request($seed->id,true);
                if (!$r || $r->state!=='queued' || $r->reservation_id!==null || $this->journal($seed->id,true)
                    || !MerchantPayoutPolicy::matches($r,$w) || !$this->sameRequest($r,$seed)) return 'retry';
                if (DB::table('merchant_payout_reservations')->where('merchant_id',$r->merchant_id)
                    ->where('request_key',hash('sha256',MerchantPayoutRequests::reservationKey($r->id)))->exists()) return 'retry';
                // A definite insufficient-funds decision without any signed/broadcast operation.
                $tx=MerchantPayoutRequests::transaction($r);
                MerchantPayoutRequests::finish($r,$tx,'failed',null,'INSUFFICIENT_FUNDS');
                return 'done';
            },3);
        }
        return 'retry';
    }

    private function fence(object $r): string
    {
        return DB::transaction(fn()=>MerchantPayoutPolicy::fence($this->wallet($r),$r->id),3);
    }

    private function quote(object $r): array
    {
        $i=$this->intent($r,'1');
        $q=$this->quotes->quote($i['network'],$i['asset'],$i['sender'],$i['recipient'],$i['amount']);
        if (($q['asset']??null)!==$r->asset || ($q['native']??null)!==MerchantBalancePolicy::native($r->network)
            || OutgoingPreflight::integer($q['amount_units']??null)!==$r->amount_units) throw new RuntimeException('Payout quote mismatch.');
        foreach (['asset_units','native_units','fee_units'] as $f) $q[$f]=OutgoingPreflight::integer($q[$f]??null);
        if ($q['fee_units']==='0' || ($q['asset']===$q['native'] && $q['asset_units']!==$q['native_units'])) throw new RuntimeException('Invalid payout quote.');
        return $q;
    }

    /** All held principals and all native fees are covered; don't double count own hold. */
    private function assertFunds(object $wallet,object $h,array $q): void
    {
        if (!OutgoingPreflight::sufficient($h->network_fee_units,$q['fee_units'])) throw new RuntimeException('Network fee exceeds payout hold.');
        $totals=MerchantPayoutReservations::totals($wallet);
        $native=$h->native_asset;
        $assetRequired=$totals['principal'][$h->asset]??'0';
        $nativeRequired=ExactUnits::add($totals['principal'][$native]??'0',$totals['gas'][$native]??'0');
        if (!OutgoingPreflight::sufficient($q['asset_units'],$assetRequired) || !OutgoingPreflight::sufficient($q['native_units'],$nativeRequired))
            throw new RuntimeException('Payout holds lack funds.');
    }

    private function validHash(string $network,mixed $h): bool
    {
        return is_string($h) && preg_match($network==='ethereum'?'/^0x[a-f0-9]{64}$/D':'/^[a-f0-9]{64}$/D',$h)===1;
    }

    private function validPayload(string $network,mixed $unsigned,mixed $signature): bool
    {
        if (!is_string($unsigned)||!is_string($signature)||strlen($unsigned)>8192) return false;
        return $network==='ethereum'?preg_match('/^0x(?:[a-fA-F0-9]{2})+$/D',$unsigned)===1 && preg_match('/^0x[a-fA-F0-9]{130}$/D',$signature)===1
            :preg_match('/^(?:[a-fA-F0-9]{2})+$/D',$unsigned)===1 && preg_match('/^[a-fA-F0-9]{130}$/D',$signature)===1;
    }

    private function sign(object $seed): string
    {
        $start=now(); $fence=$this->fence($seed); $q=$this->quote($seed);
        $params=DB::transaction(function () use ($seed,$start,$fence,$q) {
            $w=$this->wallet($seed); $r=$this->request($seed->id,true); $j=$this->journal($seed->id,true); $h=$r?$this->hold($r,true):null;
            if (!$r || !$j || $r->state!=='paying' || $j->status!==self::SIGNING || $j->tx_hash!==null || $r->signed_payload!==null || $r->broadcast_claimed_at!==null) return null;
            if (!$h || !$this->matches($r,$j,$h,$w) || !$this->sameRequest($r,$seed)) { $this->review($r,'IDENTITY_MISMATCH'); return null; }
            MerchantPayoutRequests::transaction($r);
            if (!MerchantPayoutPolicy::executionEnabled() || $start->lte(now()->subSeconds(30)) || MerchantPayoutPolicy::fence($w,$r->id)!==$fence) return null;
            $this->assertFunds($w,$h,$q);
            return [$this->intent($r,$h->network_fee_units),DB::table('merchant_wallets')->where('id',$w->id)->value('private_key')];
        },3);
        if (!$params || !is_string($params[1]) || $params[1]==='') return 'retry';
        [$intent,$key]=$params; unset($params);
        $signed=$this->gateway->sign($intent,$key); unset($key);
        $unsigned=$signed['unsigned']??null; $signature=$signed['signature']??null; $hash=$signed['hash']??null;
        if (!$this->validPayload($seed->network,$unsigned,$signature)||!$this->validHash($seed->network,$hash)) return 'retry';
        $v=$this->gateway->verify($intent,$unsigned,$signature);
        if (($v['verified']??null)!==true || ($v['hash']??null)!==$hash) return 'retry';
        $payload=Crypt::encryptString(json_encode(compact('unsigned','signature'),JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($seed,$intent,$hash,$payload) {
            $w=$this->wallet($seed); $r=$this->request($seed->id,true); $j=$this->journal($seed->id,true); $h=$r?$this->hold($r,true):null;
            if (!$r || !$j || $r->state!=='paying'||$j->status!==self::SIGNING||$j->tx_hash!==null||$r->signed_payload!==null||$r->broadcast_claimed_at!==null) return 'retry';
            if (!$h || !$this->matches($r,$j,$h,$w) || !$this->sameRequest($r,$seed) || $this->intent($r,$h->network_fee_units)!==$intent) return $this->review($r,'IDENTITY_MISMATCH');
            MerchantPayoutRequests::transaction($r);
            DB::table('merchant_payout_requests')->where('id',$r->id)->update(['signed_payload'=>$payload,'signed_at'=>now(),'updated_at'=>now()]);
            DB::table('outgoing_transfer_attempts')->where('id',$r->id)->update(['status'=>self::SIGNED,'tx_hash'=>$hash,'updated_at'=>now()]);
            return 'retry';
        },3);
    }

    private function broadcast(object $seed): string
    {
        if (!MerchantPayoutPolicy::broadcastEnabled()) return 'retry';
        $start=now(); $fence=$this->fence($seed); $q=$this->quote($seed);
        $claim=DB::transaction(function () use ($seed,$start,$fence,$q) {
            $w=$this->wallet($seed); $r=$this->request($seed->id,true); $j=$this->journal($seed->id,true); $h=$r?$this->hold($r,true):null;
            if (!$r || !$j || $r->state!=='paying' || $j->status!==self::SIGNED || $r->broadcast_claimed_at!==null) return null;
            if (!$h || !$this->matches($r,$j,$h,$w) || !$this->sameRequest($r,$seed) || !$this->validHash($r->network,$j->tx_hash)
                || !$r->signed_payload || !$r->signed_at || Carbon::parse($r->signed_at)->lte(now()->subSeconds(60))) {
                $this->review($r,'SIGNED_PAYLOAD_REVIEW'); return null;
            }
            MerchantPayoutRequests::transaction($r);
            if (!MerchantPayoutPolicy::broadcastEnabled() || $start->lte(now()->subSeconds(30)) || MerchantPayoutPolicy::fence($w,$r->id)!==$fence) return null;
            $this->assertFunds($w,$h,$q);
            try { $p=json_decode(Crypt::decryptString($r->signed_payload),true,512,JSON_THROW_ON_ERROR); }
            catch (Throwable) { $this->review($r,'SIGNED_PAYLOAD_REVIEW'); return null; }
            if (!$this->validPayload($r->network,$p['unsigned']??null,$p['signature']??null)) { $this->review($r,'SIGNED_PAYLOAD_REVIEW'); return null; }
            // Commit the exact expected hash and unknown state BEFORE any broadcast call.
            DB::table('merchant_payout_requests')->where('id',$r->id)->update(['broadcast_claimed_at'=>now(),'updated_at'=>now()]);
            DB::table('outgoing_transfer_attempts')->where('id',$r->id)->update(['status'=>self::UNKNOWN,'updated_at'=>now()]);
            return [$j->tx_hash,$p,$this->intent($r,$h->network_fee_units)];
        },3);
        if (!$claim) return 'retry';
        [$hash,$p,$intent]=$claim;
        try {
            $result=$this->gateway->broadcastPayout($intent,$p['unsigned'],$p['signature'],$hash);
            if (($result['hash']??null)===$hash && ($result['status']??null)==='submitted')
                DB::table('outgoing_transfer_attempts')->where('id',$seed->id)->where('status',self::UNKNOWN)->where('tx_hash',$hash)->update(['status'=>self::SUBMITTED,'updated_at'=>now()]);
        } catch (Throwable) { /* Exact hash retained; do not broadcast again. */ }
        return 'retry';
    }

    private function reconcile(object $seed,object $journal): string
    {
        if (!$seed->broadcast_claimed_at || !$this->validHash($seed->network,$journal->tx_hash)) return 'review';
        $check=clone $journal; $check->amount=MerchantPayoutRequests::amount($seed);
        $proof=$this->evidence->finalizedAccountingEvidence($check);
        if (!$proof || !in_array($proof['status']??null,['confirmed','failed'],true) || !is_int($proof['block_number']??null)
            || $proof['block_number']<1 || !is_string($proof['block_hash']??null) || !preg_match('/^[a-f0-9]{64}$/D',$proof['block_hash'])) return 'retry';
        $fee=OutgoingPreflight::integer($proof['fee_units']??null);
        return DB::transaction(function () use ($seed,$journal,$proof,$fee) {
            $w=$this->wallet($seed); $r=$this->request($seed->id,true); $j=$this->journal($seed->id,true); $h=$r?$this->hold($r,true):null;
            if (!$r || !$j || $r->state!=='paying'||!$r->broadcast_claimed_at || $j->tx_hash!==$journal->tx_hash
                || !in_array($j->status,[self::UNKNOWN,self::SUBMITTED],true)) return 'retry';
            if (!$h || !$this->matches($r,$j,$h,$w) || !$this->sameRequest($r,$seed) || !$this->sameJournal($j,$journal) || !OutgoingPreflight::sufficient($h->network_fee_units,$fee))
                return $this->review($r,'FINALITY_REVIEW');
            $tx=MerchantPayoutRequests::transaction($r);
            $state=$proof['status'];
            DB::table('outgoing_transfer_attempts')->where('id',$r->id)->update(['status'=>$state,'active_sender'=>null,'updated_at'=>now()]);
            // Ledger debit(s), proof, hold release, legacy status and webhook outbox are one commit.
            if ($this->ledger->finalizePayout($r->id,$proof)!=='done') throw new RuntimeException('Payout ledger settlement not committed.');
            MerchantPayoutRequests::finish($r,$tx,$state,$j->tx_hash,$state==='failed'?'NETWORK_FAILED':null,$fee);
            return 'done';
        },3);
    }

    public function process(string $id): string
    {
        if (!MerchantPayoutPolicy::recoveryEnabled() || DB::transactionLevel()!==0) return 'retry';
        $r=$this->request($id);
        if (!$r || $r->state==='review') return 'review';
        if (in_array($r->state,['confirmed','failed'],true)) return 'done';
        $j=$this->journal($id);
        if ($r->state==='paying' && $j && in_array($j->status,[self::UNKNOWN,self::SUBMITTED],true)) return $this->reconcile($r,$j);
        if (!MerchantPayoutPolicy::executionEnabled()) return 'retry';
        if ($r->state==='queued') return $this->claim($r);
        if ($r->state!=='paying' || !$j) return 'review';
        return match($j->status) {self::SIGNING=>$this->sign($r),self::SIGNED=>$this->broadcast($r),default=>'review'};
    }
}
