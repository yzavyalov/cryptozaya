<?php
namespace App\Services\Operations\Ledger;

use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\OutgoingReconciliationService;
use App\Services\Operations\RecipientAddress;
use App\Services\Operations\Sweep\MerchantSweepWallets;
use App\Services\Operations\TransferEvidence;
use App\Services\Operations\WalletBalanceSnapshot;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Wallet-level append-only movements. Incoming scanner echo is the credit leg, never a second outgoing credit. */
final class MerchantLedgerMovements
{
    public function __construct(private OutgoingReconciliationService $evidence,private MerchantLedgerPayoutSettlement $payouts) {}

    private function entry(object $opening,string $asset,string $direction,string $component,string $class,string $type,string $source,
        string $hash,int $block,string $blockHash,string $units): array
    {
        $fields=['wallet_id'=>(int)$opening->wallet_id,'merchant_id'=>(int)$opening->merchant_id,'network'=>$opening->network,'asset'=>$asset,
            'direction'=>$direction,'component'=>$component,'classification'=>$class,'source_type'=>$type,'source_id'=>$source,
            'tx_hash'=>$hash,'block_number'=>$block,'block_hash'=>$blockHash,'amount_units'=>$units];
        return $fields+['fingerprint'=>MerchantLedgerPolicy::fingerprint($fields)];
    }

    /** Validate all existing legs before inserting any new legs. */
    private function append(array $entries): bool
    {
        $new=[];
        foreach ($entries as $entry) {
            $old=DB::table('merchant_ledger_entries')->where('source_type',$entry['source_type'])
                ->where('source_id',$entry['source_id'])->where('component',$entry['component'])->lockForUpdate()->first();
            if ($old) {
                foreach ($entry as $key=>$value) if ((string)$old->$key!==(string)$value) return false;
            } else $new[]=$entry+['created_at'=>now(),'updated_at'=>now()];
        }
        if ($new) DB::table('merchant_ledger_entries')->insert($new);
        return true;
    }

    private function validBlock(string $hash,int $number,string $blockHash): bool
    {
        return $number>0 && preg_match('/^[a-f0-9]{64}$/D',$hash)===1 && preg_match('/^[a-f0-9]{64}$/D',$blockHash)===1;
    }

    private function classification(object $opening,string $address): string
    {
        $matches=MerchantSweepWallets::addressQuery('merchant_wallets',$opening->network,$address)->get(['merchant_id']);
        if ($matches->count()>1) return 'unattributed';
        if ($matches->count()===1 && MerchantSweepWallets::addressQuery('wallets',$opening->network,$address)->exists()) return 'unattributed';
        return $matches->count()===1 && (int)$matches->first()->merchant_id===(int)$opening->merchant_id?'internal':'external';
    }

    public function incoming(int $eventId): string
    {
        if (!MerchantLedgerPolicy::enabled()) return 'retry';
        $event=DB::table('incoming_transfer_events')->where('id',$eventId)->first();
        if (!$event || !in_array($event->status,['verified','credited'],true)) return 'retry';
        $recipient=RecipientAddress::canonical($event->network,$event->recipient);
        $sender=RecipientAddress::canonical($event->network,$event->sender);
        if (!$recipient || !$sender) return 'review';
        $targets=MerchantSweepWallets::addressQuery('merchant_wallets',$event->network,$recipient)->get(['id','merchant_id']);
        if ($targets->count()!==1) return 'review';
        $target=$targets->first();
        return DB::transaction(function () use ($eventId,$target,$recipient,$sender) {
            $wallet=MerchantBalancePolicy::wallet((int)$target->merchant_id,(int)$target->id);
            if (!$wallet || $wallet->address!==$recipient) return 'review';
            $opening=MerchantLedgerPolicy::opening($wallet);
            if (!$opening) return 'retry';
            $event=DB::table('incoming_transfer_events')->where('id',$eventId)->lockForUpdate()->first();
            if (!$event || !in_array($event->status,['verified','credited'],true) || $event->network!==$opening->network
                || RecipientAddress::canonical($event->network,$event->recipient)!==$recipient || RecipientAddress::canonical($event->network,$event->sender)!==$sender
                || !$this->validBlock($event->tx_hash,(int)$event->block_number,$event->block_hash)
                || !isset(MerchantBalancePolicy::assets($event->network)[$event->asset])
                || (int)$event->decimals!==MerchantBalancePolicy::assets($event->network)[$event->asset]
                || !preg_match('/^[1-9][0-9]{0,77}$/D',$event->amount_units)) return 'review';
            $native=MerchantBalancePolicy::native($event->network);
            if ($event->asset===$native) {
                if ($event->event_key!=='native:0' || $event->token_address!==null) return 'review';
            } else {
                $token=$event->network==='tron'?'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t':config('services.ethereum.tokens.'.strtolower($event->asset));
                if (!is_string($token) || RecipientAddress::canonical($event->network,$token)!==$event->token_address
                    || !preg_match('/^log:(0|[1-9][0-9]*)$/D',$event->event_key)) return 'review';
            }
            if ((int)$event->block_number===(int)$opening->block_number && $event->block_hash!==$opening->block_hash) return 'review';
            if ((int)$event->block_number<=(int)$opening->block_number) return 'done';
            $entry=$this->entry($opening,$event->asset,'credit','principal',$this->classification($opening,$sender),'incoming',(string)$eventId,
                $event->tx_hash,(int)$event->block_number,$event->block_hash,$event->amount_units);
            return $this->append([$entry])?'done':'review';
        },3);
    }

    /** Exact journal amount; never cast SQLite/legacy floats to financial evidence. */
    private function amount(object $row): ?string
    {
        if (!isset(MerchantBalancePolicy::assets($row->network)[$row->asset])) return null;
        $table=match($row->source) {'merchant_sweep'=>'merchant_sweep_transfers','merchant_fee'=>'merchant_fee_transfers','merchant_funding'=>'merchant_funding_transfers',default=>null};
        if ($table!==null && !\Illuminate\Support\Facades\Schema::hasTable($table)) return null;
        if ($table!==null) $units=DB::table($table)->where('id',$row->id)->value('amount_units');
        elseif ($row->source==='merchant_payout') $units=DB::table('merchant_payout_reservations')->where('outgoing_transfer_id',$row->id)->value('amount_units');
        else $units=is_string($row->amount)||is_int($row->amount)?TransferEvidence::units((string)$row->amount,MerchantBalancePolicy::assets($row->network)[$row->asset]):null;
        return is_string($units)&&preg_match('/^[1-9][0-9]{0,77}$/D',$units)?$units:null;
    }

    private function identity(object $row,object $wallet,?string $units): bool
    {
        return $units!==null && $row->wallet_type==='merchant_wallet' && (int)$row->wallet_id===(int)$wallet->id
            && ($row->merchant_id===null || (int)$row->merchant_id===(int)$wallet->merchant_id)
            && $row->network===$wallet->network && $row->sender===$wallet->address
            && RecipientAddress::canonical($row->network,$row->recipient)===$row->recipient
            && in_array($row->source,['manual','merchant_api','merchant_fee','merchant_sweep','merchant_payout','merchant_funding'],true)
            && in_array($row->status,['confirmed','failed'],true) && $row->active_sender===null
            && is_string($row->tx_hash) && preg_match($row->network==='ethereum'?'/^0x[a-f0-9]{64}$/D':'/^[a-f0-9]{64}$/D',$row->tx_hash);
    }

    private function fingerprint(object $row,string $units): string
    {
        return MerchantLedgerPolicy::fingerprint([$row->id,$row->source,(string)$row->wallet_id,(string)$row->merchant_id,$row->network,$row->asset,
            $row->sender,$row->recipient,$units,$row->tx_hash,$row->status,$row->request_hash]);
    }

    private function replay(object $row,object $proof,string $fingerprint): string
    {
        if (!hash_equals($proof->fingerprint,$fingerprint)) return 'review';
        if ($row->source==='merchant_payout') {
            $state=DB::table('merchant_payout_reservations')->where('outgoing_transfer_id',$row->id)->value('state');
            if ($state!==$row->status) return 'review';
        }
        return 'done';
    }

    public function outgoing(string $id): string
    {
        if (!MerchantLedgerPolicy::enabled() || DB::transactionLevel()!==0) return 'retry';
        $row=DB::table('outgoing_transfer_attempts')->where('id',$id)->first();
        if (!$row || $row->wallet_type!=='merchant_wallet' || !$row->tx_hash || !in_array($row->status,['confirmed','failed'],true)) return 'retry';
        $opening=DB::table('merchant_ledger_openings')->where('wallet_id',$row->wallet_id)->first();
        if (!$opening) return 'retry';
        $units=$this->amount($row);
        if ($units===null) return 'review';
        $fp=$this->fingerprint($row,$units);
        if ($old=DB::table('merchant_ledger_outgoing_proofs')->where('id',$id)->first()) return $this->replay($row,$old,$fp);
        $check=clone $row; $check->amount=WalletBalanceSnapshot::decimal($units,MerchantBalancePolicy::assets($row->network)[$row->asset]);
        $proof=$this->evidence->finalizedAccountingEvidence($check);
        if (!$proof) return 'retry';
        return $this->commitProof($id,$row,$opening,$proof,$units,$fp);
    }

    /** Executor supplies exact, read-only provider evidence and has already locked
     * the request, wallet, hold and journal in the surrounding transaction.
     * A non-done result MUST roll back the entire payout finalization. */
    public function finalizePayout(string $id,array $proof): string
    {
        if (!MerchantLedgerPolicy::enabled() || DB::transactionLevel()===0) return 'retry';
        $row=DB::table('outgoing_transfer_attempts')->where('id',$id)->where('source','merchant_payout')->lockForUpdate()->first();
        if (!$row || !$row->tx_hash || !in_array($row->status,['confirmed','failed'],true) || $row->active_sender!==null) return 'review';
        $opening=DB::table('merchant_ledger_openings')->where('wallet_id',$row->wallet_id)->first();
        $units=$this->amount($row);
        if (!$opening || $units===null) return 'review';
        return $this->commitProof($id,$row,$opening,$proof,$units,$this->fingerprint($row,$units));
    }

    private function commitProof(string $id,object $row,object $opening,array $proof,string $units,string $fp): string
    {
        $hash=TransferEvidence::hex($row->tx_hash);
        if (!$hash || !is_int($proof['block_number']??null) || !is_string($proof['block_hash']??null)
            || !$this->validBlock($hash,$proof['block_number'],$proof['block_hash']) || ($proof['status']??null)!==$row->status) return 'review';
        $fee=OutgoingPreflight::integer($proof['fee_units']??null);
        try {
            return DB::transaction(function () use ($id,$row,$opening,$proof,$units,$fp,$hash,$fee) {
                $wallet=MerchantBalancePolicy::wallet((int)$opening->merchant_id,(int)$opening->wallet_id);
                if (!$wallet || !($currentOpening=MerchantLedgerPolicy::opening($wallet)) || $currentOpening->checkpoint_id!==$opening->checkpoint_id) return 'review';
                $current=DB::table('outgoing_transfer_attempts')->where('id',$id)->lockForUpdate()->first();
                if (!$current || !$this->identity($current,$wallet,$this->amount($current)) || $this->amount($current)!==$units
                    || !hash_equals($fp,$this->fingerprint($current,$units))) return 'review';
                $old=DB::table('merchant_ledger_outgoing_proofs')->where('id',$id)->lockForUpdate()->first();
                if ($old) return $this->replay($current,$old,$fp);
                if ($proof['block_number']===(int)$currentOpening->block_number && $proof['block_hash']!==$currentOpening->block_hash) return 'review';
                $inOpening=$proof['block_number']<=(int)$currentOpening->block_number;
                if ($inOpening && $current->source==='merchant_payout') return 'review';
                $entries=[];
                if (!$inOpening) {
                    if ($current->status==='confirmed') $entries[]=$this->entry($currentOpening,$current->asset,'debit','principal',
                        $this->classification($currentOpening,$current->recipient),'outgoing',$id,$hash,$proof['block_number'],$proof['block_hash'],$units);
                    if ($fee!=='0') $entries[]=$this->entry($currentOpening,MerchantBalancePolicy::native($current->network),'debit','gas',
                        'network_fee','outgoing',$id,$hash,$proof['block_number'],$proof['block_hash'],$fee);
                }
                if (!$this->append($entries)) return 'review';
                DB::table('merchant_ledger_outgoing_proofs')->insert(['id'=>$id,'wallet_id'=>$wallet->id,'network'=>$current->network,'tx_hash'=>$hash,
                    'status'=>$current->status,'block_number'=>$proof['block_number'],'block_hash'=>$proof['block_hash'],'fee_units'=>$fee,
                    'in_opening'=>$inOpening,'fingerprint'=>$fp,'created_at'=>now(),'updated_at'=>now()]);
                if ($current->source==='merchant_payout' && $this->payouts->settle($current,$wallet,$fee)!=='done')
                    throw new MerchantLedgerSettlementReview('Payout hold settlement refused.');
                return 'done';
            },3);
        } catch (MerchantLedgerSettlementReview) {
            // No partial proof, ledger legs or hold mutation may survive a rejected settlement.
            return 'review';
        }
    }
}
