<?php

namespace App\Services\Operations\Fees;

use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\OutgoingReconciliationService;
use App\Services\Operations\Sweep\ExactUnits;
use App\Services\Operations\Sweep\MerchantSweepGateway;
use App\Services\Operations\Sweep\MerchantSweepQuoteProvider;
use App\Services\Operations\Sweep\MerchantSweepWallets;
use App\Services\Operations\TransferForm;
use App\Services\Operations\WalletBalanceSnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class MerchantFeeExecutor
{
    public const SOURCE='merchant_fee';
    public const SIGNING='fee_signing';
    public const SIGNED='fee_signed';
    public const UNKNOWN='fee_unknown';
    public const SUBMITTED='fee_submitted';

    public function __construct(private MerchantSweepGateway $gateway,private MerchantSweepQuoteProvider $quotes,
        private OutgoingReconciliationService $evidence,private MerchantFeeLedger $ledger) {}

    public static function enabled(): bool
    {
        return MerchantFeePolicy::planningEnabled() && config('merchant_processing.fee_execution')===true;
    }

    private function batch(string $id,bool $lock=false): ?object
    {
        return DB::table('merchant_fee_batches')->where('id',$id)->when($lock,fn($q)=>$q->lockForUpdate())->first();
    }

    private function transfer(string $id,bool $lock=false): ?object
    {
        return DB::table('merchant_fee_transfers as t')->join('outgoing_transfer_attempts as o','o.id','=','t.id')
            ->where('t.fee_batch_id',$id)->when($lock,fn($q)=>$q->lockForUpdate())
            ->first(['o.*','t.fee_batch_id','t.amount_units','t.max_fee_units','t.signed_payload','t.signed_at','t.broadcast_claimed_at','t.finalized_at']);
    }

    private function update(object $batch,string $state): void
    {
        DB::table('merchant_fee_batches')->where('id',$batch->id)->update(['state'=>$state,'updated_at'=>now()]);
    }

    private function review(object $batch): string
    {
        $this->update($batch,'review');
        return 'review';
    }

    private function entries(object $batch,bool $sourceCheck): ?array
    {
        $account=DB::table('merchant_fee_accounts')->where('id',$batch->fee_account_id)->lockForUpdate()->first();
        if (!$account || (int)$account->merchant_id!==(int)$batch->merchant_id || (int)$account->main_wallet_id!==(int)$batch->main_wallet_id
            || $account->network!==$batch->network || $account->asset!==$batch->asset || $account->main_address!==$batch->main_address
            || (int)$account->decimals!==(int)$batch->decimals || !MerchantFeePolicy::supported($batch->network,$batch->asset,(int)$batch->decimals)
            || !in_array($batch->kind,['sweep','external'],true)) return null;
        $rows=DB::table('merchant_fee_entries')->where('fee_batch_id',$batch->id)->orderBy('id')->lockForUpdate()->get();
        if ($rows->isEmpty() || $rows->count()!==(int)$batch->entry_count || $rows->count()>500
            || ($batch->kind==='external' && $rows->count()!==1)) return null;
        $sum='0'; $fingerprint=[];
        foreach ($rows as $row) {
            if ((int)$row->fee_account_id!==(int)$account->id || $row->state!=='reserved' || $row->classification!==$batch->kind
                || $row->source_type!==($batch->kind==='external'?'main_event':'sweep_batch')
                || (int)$row->rate_bps!==MerchantFeeMath::RATE_BPS || !preg_match('/^[1-9][0-9]{0,77}$/D',$row->fee_units)
                || !preg_match('/^[1-9][0-9]{0,77}$/D',$row->base_units)
                || !preg_match('/^[a-f0-9]{64}$/D',$row->evidence_hash)) return null;
            $direct=$batch->kind==='external';
            $math=MerchantFeeMath::calculate($row->base_units,(int)$row->carry_before);
            if ($math['fee_units']!==$row->fee_units || ($direct?((int)$row->carry_before!==0 || (int)$row->carry_after!==0):
                ($math['remainder']!==(int)$row->carry_after))) return null;
            if ($sourceCheck && !$this->ledger->sourceMatches($account,$row)) return null;
            $sum=ExactUnits::add($sum,$row->fee_units);
            $fingerprint[]=[(string)$row->id,$row->source_type,$row->source_id,$row->evidence_hash,$row->base_units,$row->fee_units,(int)$row->carry_before,(int)$row->carry_after];
        }
        return $sum===$batch->fee_units?$fingerprint:null;
    }

    private function wallet(object $batch): ?object
    {
        if (MerchantFeePolicy::serviceAddress($batch->network)!==$batch->service_address || $batch->service_address===$batch->main_address
            || MerchantSweepWallets::addressQuery('merchant_wallets',$batch->network,$batch->service_address)->exists()) return null;
        return MerchantFeePolicy::mainWallet((int)$batch->merchant_id,(int)$batch->main_wallet_id,$batch->network,$batch->main_address);
    }

    private function intent(object $batch,string $fee): array
    {
        $amount=WalletBalanceSnapshot::decimal($batch->fee_units,(int)$batch->decimals);
        TransferForm::validate($batch->network,$batch->asset,$amount,$batch->service_address);
        return ['network'=>$batch->network,'asset'=>$batch->asset,'sender'=>$batch->main_address,'recipient'=>$batch->service_address,
            'amount'=>$amount,'maxFeeUnits'=>OutgoingPreflight::integer($fee)];
    }

    private function fingerprint(object $batch,array $intent,array $entries): string
    {
        return hash('sha256',json_encode([$batch->id,(string)$batch->main_wallet_id,(string)$batch->merchant_id,$intent,$entries],JSON_THROW_ON_ERROR));
    }

    private function senderLock(object $batch): string { return hash('sha256',$batch->network.':'.$batch->main_address); }

    private function matches(object $batch,object $row,array $entries): bool
    {
        return $batch->state==='paying' && $row->source===self::SOURCE && $row->wallet_type==='merchant_wallet'
            && $row->user_id===null && $row->merchant_transaction_id===null && (int)$row->merchant_id===(int)$batch->merchant_id
            && (int)$row->wallet_id===(int)$batch->main_wallet_id && $row->network===$batch->network && $row->asset===$batch->asset
            && $row->sender===$batch->main_address && $row->recipient===$batch->service_address && $row->amount_units===$batch->fee_units
            && $row->active_sender===$this->senderLock($batch)
            && hash_equals($row->request_hash,$this->fingerprint($batch,$this->intent($batch,$row->max_fee_units),$entries));
    }

    private function quote(object $batch): array
    {
        $intent=$this->intent($batch,'1');
        $q=$this->quotes->quote($intent['network'],$intent['asset'],$intent['sender'],$intent['recipient'],$intent['amount']);
        if (OutgoingPreflight::integer($q['amount_units']??null)!==$batch->fee_units || OutgoingPreflight::integer($q['fee_units']??null)==='0')
            throw new \RuntimeException('Fee quote mismatch.');
        return $q;
    }

    private function reserve(object $wallet,object $batch,array $q,?string $cap=null): void
    {
        if ($cap!==null) {
            if (!OutgoingPreflight::sufficient($cap,$q['fee_units'])) throw new \RuntimeException('Fee quote exceeds signed cap.');
            $q['fee_units']=$cap;
        }
        MerchantFeeLiabilities::assertFunds($wallet,$batch->asset,$q,true);
    }

    private function claim(object $batch): string
    {
        $q=$this->quote($batch);
        return DB::transaction(function () use ($batch,$q) {
            $current=$this->batch($batch->id,true);
            if (!$current || $current->state!=='planned') return 'retry';
            if ($this->transfer($current->id,true)) return $this->review($current);
            $wallet=$this->wallet($current); $entries=$this->entries($current,true);
            if (!$wallet || !$entries) return $this->review($current);
            $fee=OutgoingPreflight::integer($q['fee_units']);
            $intent=$this->intent($current,$fee);
            if ($intent!==$this->intent($batch,$fee)) return 'retry';
            if (DB::table('outgoing_transfer_attempts')->where('active_sender',$this->senderLock($current))->lockForUpdate()->first(['id'])) return 'retry';
            \App\Services\Operations\Balances\MerchantPayoutReservations::guardWallet($wallet);
            $this->reserve($wallet,$current,$q);
            $id=(string)Str::uuid();
            DB::table('outgoing_transfer_attempts')->insert([
                'id'=>$id,'user_id'=>null,'source'=>self::SOURCE,'merchant_id'=>$current->merchant_id,'merchant_transaction_id'=>null,
                'wallet_type'=>'merchant_wallet','wallet_id'=>$current->main_wallet_id,'network'=>$current->network,'sender'=>$current->main_address,
                'recipient'=>$current->service_address,'asset'=>$current->asset,'amount'=>$intent['amount'],
                'request_hash'=>$this->fingerprint($current,$intent,$entries),'status'=>self::SIGNING,'active_sender'=>$this->senderLock($current),
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            DB::table('merchant_fee_transfers')->insert(['id'=>$id,'fee_batch_id'=>$current->id,'amount_units'=>$current->fee_units,
                'max_fee_units'=>$fee,'created_at'=>now(),'updated_at'=>now()]);
            $this->update($current,'paying');
            return 'retry';
        },3);
    }

    private function validHash(string $network, mixed $hash): bool
    {
        return is_string($hash) && preg_match($network==='ethereum'?'/^0x[a-f0-9]{64}$/D':'/^[a-f0-9]{64}$/D',$hash)===1;
    }

    private function validPayload(string $network, mixed $unsigned, mixed $signature): bool
    {
        if (!is_string($unsigned) || !is_string($signature) || strlen($unsigned)>8192) return false;
        return $network==='ethereum'
            ? preg_match('/^0x(?:[a-fA-F0-9]{2})+$/D',$unsigned)===1 && preg_match('/^0x[a-fA-F0-9]{130}$/D',$signature)===1
            : preg_match('/^(?:[a-fA-F0-9]{2})+$/D',$unsigned)===1 && preg_match('/^[a-fA-F0-9]{130}$/D',$signature)===1;
    }

    private function sign(object $batch,object $row): string
    {
        $q=$this->quote($batch);
        $key=DB::transaction(function () use ($batch,$row,$q) {
            $current=$this->batch($batch->id,true); $t=$this->transfer($batch->id,true);
            if (!$current || !$t || $t->id!==$row->id || $t->status!==self::SIGNING || $t->tx_hash!==null || $t->signed_payload!==null) return null;
            $wallet=$this->wallet($current); $entries=$this->entries($current,true);
            if (!$wallet || !$entries || !$this->matches($current,$t,$entries)) { $this->review($current); return null; }
            $this->reserve($wallet,$current,$q,$t->max_fee_units);
            return DB::table('merchant_wallets')->where('id',$wallet->id)->value('private_key');
        },3);
        if (!is_string($key) || $key==='') return 'retry';
        $intent=$this->intent($batch,$row->max_fee_units);
        $signed=$this->gateway->sign($intent,$key); unset($key);
        $unsigned=$signed['unsigned']??null; $signature=$signed['signature']??null; $hash=$signed['hash']??null;
        if (!$this->validPayload($batch->network,$unsigned,$signature) || !$this->validHash($batch->network,$hash)) return 'retry';
        $verified=$this->gateway->verify($intent,$unsigned,$signature);
        if (($verified['verified']??null)!==true || ($verified['hash']??null)!==$hash) return 'retry';
        $payload=Crypt::encryptString(json_encode(compact('unsigned','signature'),JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($batch,$row,$hash,$payload) {
            $current=$this->batch($batch->id,true); $t=$this->transfer($batch->id,true);
            if (!$current || !$t || $t->id!==$row->id || $t->status!==self::SIGNING || $t->tx_hash!==null || $t->signed_payload!==null) return 'retry';
            $entries=$this->entries($current,true);
            if (!$this->wallet($current) || !$entries || !$this->matches($current,$t,$entries)) return $this->review($current);
            DB::table('merchant_fee_transfers')->where('id',$t->id)->update(['signed_payload'=>$payload,'signed_at'=>now(),'updated_at'=>now()]);
            DB::table('outgoing_transfer_attempts')->where('id',$t->id)->update(['tx_hash'=>$hash,'status'=>self::SIGNED,'updated_at'=>now()]);
            return 'retry';
        },3);
    }

    private function broadcast(object $batch,object $row): string
    {
        if (config('merchant_processing.fee_broadcast')!==true) return 'retry';
        $q=$this->quote($batch);
        $claim=DB::transaction(function () use ($batch,$row,$q) {
            $current=$this->batch($batch->id,true); $t=$this->transfer($batch->id,true);
            if (!$current || !$t || $t->id!==$row->id || $t->status!==self::SIGNED || $t->broadcast_claimed_at!==null) return null;
            $wallet=$this->wallet($current); $entries=$this->entries($current,true);
            if (!$wallet || !$entries || !$this->matches($current,$t,$entries) || !$this->validHash($t->network,$t->tx_hash)
                || !$t->signed_payload || !$t->signed_at || Carbon::parse($t->signed_at)->lte(now()->subSeconds(60))) { $this->review($current); return null; }
            $this->reserve($wallet,$current,$q,$t->max_fee_units);
            try { $payload=json_decode(Crypt::decryptString($t->signed_payload),true,512,JSON_THROW_ON_ERROR); }
            catch (Throwable) { $this->review($current); return null; }
            if (!$this->validPayload($t->network,$payload['unsigned']??null,$payload['signature']??null)) { $this->review($current); return null; }
            DB::table('merchant_fee_transfers')->where('id',$t->id)->update(['broadcast_claimed_at'=>now(),'updated_at'=>now()]);
            DB::table('outgoing_transfer_attempts')->where('id',$t->id)->update(['status'=>self::UNKNOWN,'updated_at'=>now()]);
            return [$t,$payload,$this->intent($current,$t->max_fee_units)];
        },3);
        if (!$claim) return 'retry';
        [$t,$payload,$intent]=$claim;
        try {
            $result=$this->gateway->broadcastFee($intent,$payload['unsigned'],$payload['signature'],$t->tx_hash);
            if (($result['hash']??null)===$t->tx_hash && ($result['status']??null)==='submitted')
                DB::table('outgoing_transfer_attempts')->where('id',$t->id)->where('status',self::UNKNOWN)->where('tx_hash',$t->tx_hash)
                    ->update(['status'=>self::SUBMITTED,'updated_at'=>now()]);
        } catch (Throwable) { /* Unknown: never broadcast again. */ }
        return 'retry';
    }

    private function reconcile(object $batch,object $row): string
    {
        if (!$this->validHash($row->network,$row->tx_hash) || !$row->broadcast_claimed_at) return 'review';
        $proof=clone $row; $proof->amount=$this->intent($batch,$row->max_fee_units)['amount'];
        $status=$this->evidence->finalizedEvidence($proof);
        if (!in_array($status,['confirmed','failed'],true)) return 'retry';
        return DB::transaction(function () use ($batch,$row,$status) {
            $current=$this->batch($batch->id,true); $t=$this->transfer($batch->id,true);
            if (!$current || !$t || $t->id!==$row->id || $t->tx_hash!==$row->tx_hash || !$t->broadcast_claimed_at
                || !in_array($t->status,[self::UNKNOWN,self::SUBMITTED],true)) return 'retry';
            $entries=$this->entries($current,false);
            if (!$entries || !$this->matches($current,$t,$entries)) return $this->review($current);
            DB::table('outgoing_transfer_attempts')->where('id',$t->id)->update(['status'=>$status,'active_sender'=>null,'updated_at'=>now()]);
            DB::table('merchant_fee_transfers')->where('id',$t->id)->update(['finalized_at'=>now(),'signed_payload'=>null,'updated_at'=>now()]);
            if ($status==='failed') return $this->review($current);
            $changed=DB::table('merchant_fee_entries')->where('fee_batch_id',$current->id)->where('state','reserved')->update(['state'=>'paid','updated_at'=>now()]);
            if ($changed!==(int)$current->entry_count) throw new \RuntimeException('Fee settlement conflict.');
            $this->update($current,'paid');
            return 'done';
        },3);
    }

    public function process(string $id): string
    {
        if (!self::enabled() || DB::transactionLevel()!==0) return 'retry';
        $batch=$this->batch($id);
        if (!$batch || $batch->state==='review') return 'review';
        if ($batch->state==='paid') return 'done';
        if ($batch->state==='planned') return $this->claim($batch);
        if ($batch->state!=='paying' || !($row=$this->transfer($id))) return 'review';
        return match($row->status) {
            self::SIGNING=>$this->sign($batch,$row),
            self::SIGNED=>$this->broadcast($batch,$row),
            self::UNKNOWN,self::SUBMITTED=>$this->reconcile($batch,$row),
            default=>'review',
        };
    }
}
