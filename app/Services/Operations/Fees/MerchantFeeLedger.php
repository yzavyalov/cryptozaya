<?php

namespace App\Services\Operations\Fees;

use App\Services\Operations\CreditBoundary;
use App\Services\Operations\IncomingCreditService;
use App\Services\Operations\RecipientAddress;
use App\Services\Operations\Sweep\ExactUnits;
use App\Services\Operations\Sweep\MerchantSweepWallets;
use App\Services\Operations\TransferEvidence;
use App\Services\Operations\WalletBalanceSnapshot;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Immutable fee source accounting only. Never debits funds, signs or broadcasts. */
final class MerchantFeeLedger
{
    private function entry(string $type,string $id): ?object
    {
        return DB::table('merchant_fee_entries')->where('source_type',$type)->where('source_id',$id)->lockForUpdate()->first();
    }

    private function result(object $entry): string
    {
        return $entry->state==='review'?'review':'done';
    }

    private function account(object $wallet,string $asset,int $decimals,string $address): object
    {
        $q=DB::table('merchant_fee_accounts')->where('main_wallet_id',$wallet->id)->where('asset',$asset);
        $account=$q->lockForUpdate()->first();
        if (!$account) {
            DB::table('merchant_fee_accounts')->insert([
                'merchant_id'=>$wallet->merchant_id,'main_wallet_id'=>$wallet->id,'network'=>$wallet->network,
                'asset'=>$asset,'decimals'=>$decimals,'main_address'=>$address,'sweep_remainder'=>0,
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            $account=$q->lockForUpdate()->first();
        }
        if (!$account || (int)$account->merchant_id!==(int)$wallet->merchant_id || $account->network!==$wallet->network
            || (int)$account->decimals!==$decimals || $account->main_address!==$address) throw new RuntimeException('Fee account identity changed.');
        return $account;
    }

    private function record(object $wallet,string $asset,int $decimals,string $address,string $type,string $id,
        string $hash,string $units,string $classification,?string $reason=null): string
    {
        if ($old=$this->entry($type,$id)) return $this->result($old);
        $account=$this->account($wallet,$asset,$decimals,$address);
        $charge=in_array($classification,['sweep','external'],true);
        $carry=$classification==='sweep'?(int)$account->sweep_remainder:0;
        $calculated=$charge?MerchantFeeMath::calculate($units,$carry):['fee_units'=>'0','remainder'=>0];
        $fee=$calculated['fee_units'];
        $state=$classification==='review'?'review':($charge?($fee==='0'?'zero':'pending'):'excluded');
        DB::table('merchant_fee_entries')->insert([
            'fee_account_id'=>$account->id,'source_type'=>$type,'source_id'=>$id,'evidence_hash'=>$hash,
            'classification'=>$classification,'rate_bps'=>$charge?MerchantFeeMath::RATE_BPS:0,
            'base_units'=>$units,'fee_units'=>$fee,'carry_before'=>$carry,
            'carry_after'=>$classification==='sweep'?$calculated['remainder']:0,
            'state'=>$state,'reason'=>$reason,'created_at'=>now(),'updated_at'=>now(),
        ]);
        if ($classification==='sweep') DB::table('merchant_fee_accounts')->where('id',$account->id)
            ->update(['sweep_remainder'=>$calculated['remainder'],'updated_at'=>now()]);
        return $state==='review'?'review':'done';
    }

    private function validUnits(string $units): bool
    {
        return preg_match('/^[1-9][0-9]{0,77}$/D',$units)===1 && strlen(TransferEvidence::decimalHex($units))<=64;
    }

    private function sweepTransfer(string $id): ?object
    {
        return DB::table('merchant_sweep_transfers as t')->join('outgoing_transfer_attempts as o','o.id','=','t.id')
            ->where('t.sweep_batch_id',$id)->where('t.purpose','sweep')->lockForUpdate()
            ->first(['o.*','t.sweep_batch_id','t.amount_units','t.max_fee_units','t.finalized_at','t.broadcast_claimed_at']);
    }

    private function validSweep(object $batch,object $row): bool
    {
        $hash=$batch->network==='ethereum'?'/^0x[a-f0-9]{64}$/D':'/^[a-f0-9]{64}$/D';
        if ($batch->state!=='collected' || $batch->active_wallet_id!==null || !MerchantFeePolicy::supported($batch->network,$batch->asset,(int)$batch->decimals)
            || !$this->validUnits($batch->principal_units) || $row->source!=='merchant_sweep' || $row->status!=='confirmed'
            || $row->active_sender!==null || $row->user_id!==null || $row->merchant_transaction_id!==null || $row->finalized_at===null || $row->broadcast_claimed_at===null || !is_string($row->tx_hash)
            || preg_match($hash,$row->tx_hash)!==1 || $row->wallet_type!=='merchant_wallet' || (int)$row->wallet_id!==(int)$batch->source_wallet_id
            || (int)$row->merchant_id!==(int)$batch->merchant_id || $row->network!==$batch->network || $row->asset!==$batch->asset
            || $row->sender!==$batch->source_address || $row->recipient!==$batch->main_address || $row->amount_units!==$batch->principal_units
            || !is_string($row->max_fee_units) || !preg_match('/^[1-9][0-9]{0,77}$/D',$row->max_fee_units)) return false;
        // The same immutable fingerprint used in 03B binds the finalized operation.
        $intent=['network'=>$row->network,'asset'=>$row->asset,'sender'=>$row->sender,'recipient'=>$row->recipient,
            'amount'=>WalletBalanceSnapshot::decimal($row->amount_units,(int)$batch->decimals),'maxFeeUnits'=>$row->max_fee_units];
        return hash_equals($row->request_hash,hash('sha256',json_encode([$batch->id,'sweep',$intent],JSON_THROW_ON_ERROR)));
    }

    /** Rebind a reserved fee to its original verified source before signing. */
    public function sourceMatches(object $account, object $entry): bool
    {
        if ($entry->source_type==='sweep_batch' && $entry->classification==='sweep') {
            $batch=DB::table('merchant_sweep_batches')->where('id',$entry->source_id)->first();
            $row=$this->sweepTransfer($entry->source_id);
            $matches=$batch && $row && $this->validSweep($batch,$row)
                && (int)$batch->main_wallet_id===(int)$account->main_wallet_id
                && (int)$batch->merchant_id===(int)$account->merchant_id && $batch->network===$account->network
                && $batch->asset===$account->asset && $batch->main_address===$account->main_address
                && $batch->principal_units===$entry->base_units && TransferEvidence::hex($row->tx_hash)===$entry->evidence_hash;
            if (!$matches) return false;
            $receipts=DB::table('merchant_sweep_receipts as r')->join('incoming_transfer_credits as c','c.id','=','r.incoming_transfer_credit_id')
                ->join('incoming_transfer_events as e','e.id','=','c.incoming_transfer_event_id')
                ->where('r.sweep_batch_id',$batch->id)->get(['r.amount_units as reserved_units','c.*','e.status as event_status',
                    'e.amount_units as event_units','e.network as event_network','e.asset as event_asset','e.recipient as event_recipient']);
            if ($receipts->count()!==(int)$batch->receipt_count || $receipts->isEmpty() || $receipts->count()>500) return false;
            $sum='0';
            foreach ($receipts as $receipt) {
                if ($receipt->wallet_type!=='merchant' || (int)$receipt->merchant_id!==(int)$batch->merchant_id
                    || (int)$receipt->wallet_id!==(int)$batch->source_wallet_id || (int)$receipt->merchant_transaction_id!==(int)$batch->merchant_transaction_id
                    || $receipt->network!==$batch->network || $receipt->asset!==$batch->asset || $receipt->event_status!=='credited'
                    || $receipt->event_network!==$batch->network || $receipt->event_asset!==$batch->asset
                    || $receipt->amount_units!==$receipt->reserved_units || $receipt->event_units!==$receipt->reserved_units
                    || !$this->validUnits($receipt->reserved_units)
                    || !IncomingCreditService::addressMatches($batch->network,$batch->source_address,$receipt->event_recipient)) return false;
                $sum=ExactUnits::add($sum,$receipt->reserved_units);
            }
            return $sum===$entry->base_units;
        }
        if ($entry->source_type!=='main_event' || $entry->classification!=='external'
            || !preg_match('/^[1-9][0-9]{0,17}$/D',$entry->source_id)) return false;
        $event=DB::table('incoming_transfer_events')->where('id',$entry->source_id)->first();
        if (!$event || $event->status!=='verified' || $event->network!==$account->network || $event->asset!==$account->asset
            || (int)$event->decimals!==(int)$account->decimals || $event->amount_units!==$entry->base_units
            || $event->tx_hash!==$entry->evidence_hash || !IncomingCreditService::addressMatches($account->network,$account->main_address,$event->recipient)
            || !RecipientAddress::canonical($account->network,$event->sender)) return false;
        $boundary=DB::table('crypto_scan_boundaries')->where('network',$account->network)->first();
        if (!$boundary || (int)$boundary->first_credit_block<=0
            || !CreditBoundary::allows($account->network,(int)$event->block_number,(int)$boundary->first_credit_block)) return false;
        $native=$account->network==='ethereum'?'ETH':'TRX';
        if ($account->asset===$native) {
            if ($event->event_key!=='native:0' || $event->token_address!==null) return false;
        } else {
            $token=$account->network==='tron'?'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t':config('services.ethereum.tokens.'.strtolower($account->asset));
            if (!is_string($token) || RecipientAddress::canonical($account->network,$token)!==$event->token_address
                || !preg_match('/^log:(0|[1-9][0-9]*)$/D',$event->event_key)) return false;
        }
        return !MerchantSweepWallets::addressQuery('merchant_wallets',$account->network,$event->sender)->exists();
    }

    public function accrueSweep(string $id): string
    {
        if (!MerchantFeePolicy::enabled()) return 'retry';
        return DB::transaction(function () use ($id) {
            $batch=DB::table('merchant_sweep_batches')->where('id',$id)->lockForUpdate()->first();
            if (!$batch) return 'review';
            if ($old=$this->entry('sweep_batch',$id)) return $this->result($old);
            if ($batch->state!=='collected') return 'retry';
            $wallet=MerchantFeePolicy::mainWallet((int)$batch->merchant_id,(int)$batch->main_wallet_id,$batch->network,$batch->main_address);
            $row=$this->sweepTransfer($id);
            if (!$wallet || !$row || !$this->validSweep($batch,$row)) return 'review';
            $credits=DB::table('merchant_sweep_receipts as r')->join('incoming_transfer_credits as c','c.id','=','r.incoming_transfer_credit_id')
                ->join('incoming_transfer_events as e','e.id','=','c.incoming_transfer_event_id')
                ->where('r.sweep_batch_id',$id)->get(['c.*','r.amount_units as reserved_units','e.status as event_status',
                    'e.amount_units as event_units','e.network as event_network','e.asset as event_asset','e.decimals as event_decimals',
                    'e.recipient as event_recipient','e.block_number as event_block']);
            $boundary=DB::table('crypto_scan_boundaries')->where('network',$batch->network)->first();
            if (!$boundary || (int)$boundary->first_credit_block<=0) return 'retry';
            if ($credits->isEmpty() || $credits->count()!==(int)$batch->receipt_count || $credits->count()>500) return 'review';
            $sum='0';
            foreach ($credits as $credit) {
                if ((int)$credit->id<(int)MerchantFeePolicy::creditFloor() || $credit->wallet_type!=='merchant' || $credit->user_id!==null
                    || (int)$credit->merchant_id!==(int)$batch->merchant_id || (int)$credit->wallet_id!==(int)$batch->source_wallet_id
                    || (int)$credit->merchant_transaction_id!==(int)$batch->merchant_transaction_id || $credit->network!==$batch->network
                    || $credit->asset!==$batch->asset || (int)$credit->decimals!==(int)$batch->decimals
                    || $credit->event_status!=='credited' || $credit->event_units!==$credit->reserved_units || $credit->amount_units!==$credit->reserved_units
                    || $credit->event_network!==$batch->network || $credit->event_asset!==$batch->asset || (int)$credit->event_decimals!==(int)$batch->decimals
                    || !IncomingCreditService::addressMatches($batch->network,$batch->source_address,$credit->event_recipient)
                    || !CreditBoundary::allows($batch->network,(int)$credit->event_block,(int)$boundary->first_credit_block)
                    || !$this->validUnits($credit->reserved_units)) return 'review';
                $sum=ExactUnits::add($sum,$credit->reserved_units);
            }
            if ($sum!==$batch->principal_units) return 'review';
            return $this->record($wallet,$batch->asset,(int)$batch->decimals,$batch->main_address,'sweep_batch',$id,
                TransferEvidence::hex($row->tx_hash),$sum,'sweep');
        },3);
    }

    public function accrueMain(int $id): string
    {
        if (!MerchantFeePolicy::enabled()) return 'retry';
        if ($id<(int)MerchantFeePolicy::eventFloor()) return 'review';
        return DB::transaction(function () use ($id) {
            $event=DB::table('incoming_transfer_events')->where('id',$id)->lockForUpdate()->first();
            if (!$event) return 'review';
            if ($old=$this->entry('main_event',(string)$id)) return $this->result($old);
            if ($event->status!=='verified') return $event->status==='observed'?'retry':'review';
            $network=$event->network; $asset=$event->asset; $decimals=(int)$event->decimals;
            if (!MerchantFeePolicy::supported($network,$asset,$decimals) || !$this->validUnits($event->amount_units)
                || !preg_match('/^[a-f0-9]{64}$/D',$event->tx_hash)) return 'review';
            $native=$network==='ethereum'?'ETH':'TRX';
            if ($asset===$native) {
                if ($event->event_key!=='native:0' || $event->token_address!==null) return 'review';
            } else {
                $token=$network==='tron'?'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t':config('services.ethereum.tokens.'.strtolower($asset));
                $canonicalToken=is_string($token)?RecipientAddress::canonical($network,$token):null;
                if ($canonicalToken===null || $event->token_address!==$canonicalToken
                    || !preg_match('/^log:(0|[1-9][0-9]*)$/D',$event->event_key)) return 'review';
            }
            $address=RecipientAddress::canonical($network,$event->recipient);
            $sender=RecipientAddress::canonical($network,$event->sender);
            if (!$address || !$sender) return 'review';
            $boundary=DB::table('crypto_scan_boundaries')->where('network',$network)->first();
            if (!$boundary || (int)$boundary->first_credit_block<=0) return 'retry';
            if (!CreditBoundary::allows($network,(int)$event->block_number,(int)$boundary->first_credit_block)) return 'review';
            $wallets=MerchantSweepWallets::addressQuery('merchant_wallets',$network,$address)->get(['id','merchant_id','status']);
            if ($wallets->count()!==1 || (int)$wallets->first()->status!==3) return 'review';
            $main=$wallets->first();
            $wallet=MerchantFeePolicy::mainWallet((int)$main->merchant_id,(int)$main->id,$network,$address);
            if (!$wallet) return 'review';
            $record=fn(string $class,?string $reason=null)=>$this->record($wallet,$asset,$decimals,$address,
                'main_event',(string)$id,$event->tx_hash,$event->amount_units,$class,$reason);
            // Match persisted transaction identity first, including unacknowledged sends.
            $txHash=$network==='ethereum'?'0x'.$event->tx_hash:$event->tx_hash;
            $out=DB::table('outgoing_transfer_attempts')->where('network',$network)->where('tx_hash',$txHash)->first();
            if ($out && $out->source==='merchant_sweep') {
                $link=DB::table('merchant_sweep_transfers')->where('id',$out->id)->first(['sweep_batch_id','purpose','amount_units']);
                if (!$link || $link->purpose!=='sweep' || $link->amount_units!==$event->amount_units
                    || $out->sender!==$sender || $out->recipient!==$address || $out->asset!==$asset
                    || (int)$out->merchant_id!==(int)$wallet->merchant_id) return $record('review','sweep_echo_mismatch');
                $batch=DB::table('merchant_sweep_batches')->where('id',$link->sweep_batch_id)->first();
                if (!$batch || (int)$batch->main_wallet_id!==(int)$wallet->id) return $record('review','sweep_echo_mismatch');
                if ($out->status==='failed' || $batch->state==='review') return $record('review','sweep_echo_conflict');
                if ($out->status!=='confirmed' || $batch->state!=='collected') return 'retry';
                // The finalized batch itself is the unique charge source, not its scanner echo.
                return $record('sweep_echo','fee_from_finalized_batch');
            }
            $senders=MerchantSweepWallets::addressQuery('merchant_wallets',$network,$sender)->get(['id','merchant_id','status']);
            if ($senders->count()>1) return $record('review','ambiguous_sender');
            if ($senders->count()===1) {
                $from=$senders->first();
                if ((int)$from->merchant_id!==(int)$wallet->merchant_id) return $record('review','cross_merchant_sender');
                if ((int)$from->status===1) return $record('review','unattributed_deposit_sender');
                if (in_array((int)$from->status,[2,3],true)) {
                    // Same merchant payout/main returns are internal; require unambiguous ownership.
                    if (MerchantSweepWallets::addressQuery('wallets',$network,$sender)->exists()) return $record('review','ambiguous_sender');
                    return $record('internal','same_merchant_wallet');
                }
                return $record('review','unknown_wallet_role');
            }
            // Ordinary personal wallets are external to this merchant. Charge each separately.
            return $record('external');
        },3);
    }
}
