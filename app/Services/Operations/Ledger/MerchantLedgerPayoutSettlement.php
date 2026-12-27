<?php
namespace App\Services\Operations\Ledger;

use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\TransferEvidence;
use App\Services\Operations\Balances\MerchantBalancePolicy;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Future payout executor's attachment contract; this class does not create, sign or broadcast a payment. */
final class MerchantLedgerPayoutSettlement
{
    private function matches(object $hold,object $row,object $wallet): bool
    {
        $decimals=MerchantBalancePolicy::assets($wallet->network)[$row->asset]??null;
        return $decimals!==null && (int)$wallet->status===2 && $row->wallet_type==='merchant_wallet' && $row->source==='merchant_payout'
            && (int)$hold->merchant_id===(int)$wallet->merchant_id && (int)$row->merchant_id===(int)$wallet->merchant_id
            && (int)$hold->wallet_id===(int)$wallet->id && (int)$row->wallet_id===(int)$wallet->id
            && $hold->network===$wallet->network && $row->network===$wallet->network && $hold->sender===$wallet->address && $row->sender===$wallet->address
            && $hold->recipient===$row->recipient && $hold->asset===$row->asset
            && (is_string($row->amount)||is_int($row->amount)) && TransferEvidence::units((string)$row->amount,$decimals)===$hold->amount_units
            && hash_equals($hold->request_hash,$row->request_hash);
    }

    /** Caller must create future outgoing journal and attach in ONE DB transaction. Tests only in 05B. */
    public function attach(int $merchantId,string $reservationId,string $operationId): void
    {
        if (!MerchantLedgerPolicy::enabled() || !MerchantBalancePolicy::reservationEnabled() || DB::transactionLevel()===0) throw new RuntimeException('Payout attachment unavailable.');
        $seed=DB::table('merchant_payout_reservations')->where('merchant_id',$merchantId)->where('id',$reservationId)->first();
        if (!$seed) throw new RuntimeException('Payout hold unavailable.');
        $wallet=MerchantBalancePolicy::wallet($merchantId,(int)$seed->wallet_id);
        if (!$wallet || !MerchantLedgerPolicy::opening($wallet)) throw new RuntimeException('Payout opening unavailable.');
        $hold=DB::table('merchant_payout_reservations')->where('id',$reservationId)->lockForUpdate()->first();
        $row=DB::table('outgoing_transfer_attempts')->where('id',$operationId)->lockForUpdate()->first();
        if (!$row || !$hold || !$this->matches($hold,$row,$wallet) || $row->status!=='payout_signing'
            || $row->tx_hash!==null || $row->active_sender!==hash('sha256',$wallet->network.':'.$wallet->address))
            throw new RuntimeException('Payout journal identity mismatch.');
        if ($hold->state==='attached' && $hold->outgoing_transfer_id===$operationId) return;
        if ($hold->state!=='held' || $hold->outgoing_transfer_id!==null) throw new RuntimeException('Payout hold already consumed.');
        DB::table('merchant_payout_reservations')->where('id',$reservationId)->update(['state'=>'attached','outgoing_transfer_id'=>$operationId,'updated_at'=>now()]);
    }

    /** Caller has already committed exact ledger legs and proof within this same transaction. */
    public function settle(object $row,object $wallet,string $fee): string
    {
        if (DB::transactionLevel()===0) throw new RuntimeException('Payout settlement requires a transaction.');
        $hold=DB::table('merchant_payout_reservations')->where('outgoing_transfer_id',$row->id)->lockForUpdate()->first();
        $proof=DB::table('merchant_ledger_outgoing_proofs')->where('id',$row->id)->first();
        if (!$hold || !$proof || !$this->matches($hold,$row,$wallet) || $hold->state!=='attached'
            || !in_array($row->status,['confirmed','failed'],true) || $proof->status!==$row->status || $proof->fee_units!==$fee
            || (int)$proof->wallet_id!==(int)$wallet->id || $proof->network!==$row->network
            || $proof->tx_hash!==TransferEvidence::hex((string)$row->tx_hash)
            || $proof->in_opening || $row->active_sender!==null || !OutgoingPreflight::sufficient($hold->network_fee_units,$fee)) {
            if ($hold && $hold->state==='attached') DB::table('merchant_payout_reservations')->where('id',$hold->id)->update(['state'=>'review','updated_at'=>now()]);
            return 'review';
        }
        DB::table('merchant_payout_reservations')->where('id',$hold->id)->update(['state'=>$row->status,'settled_at'=>now(),'updated_at'=>now()]);
        return 'done';
    }
}
