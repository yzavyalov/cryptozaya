<?php

namespace App\Services\Merchants;

use App\Services\Operations\CurrencyService;
use App\Services\Operations\MerchantDepositProgress;
use App\Services\Operations\Payouts\MerchantPayoutRequests;
use App\Services\Operations\WalletBalanceSnapshot;
use App\Services\Operations\Balances\MerchantBalancePolicy;
use Illuminate\Support\Facades\DB;
use Throwable;

final class MerchantFinanceHistory
{
    public static function amount(mixed $units, int $decimals): string
    {
        if ($units===null) return 'Unknown';
        try { return WalletBalanceSnapshot::decimal($units,$decimals); }
        catch (Throwable) { return 'Unknown'; }
    }

    public function transactions(int $merchant,string $type)
    {
        $rows=DB::table('merchant_transactions as t')->leftJoin('currencies as c',fn($j)=>$j->on('c.id','=','t.currency_id')->on('c.network','=','t.network'))
            ->where('t.merchant_id',$merchant)->where('t.type_transactions',$type==='deposits'?1:2)
            ->orderByDesc('t.id')->paginate(25,['t.id','t.merchant_id','t.network','t.wallet_to','t.wallet_from','t.sum','t.created_at','t.status',
                't.merchant_system_transaction_id','c.name as currency'])->withQueryString();
        $ids=$rows->getCollection()->pluck('id');
        if ($type==='deposits') {
            $requests=DB::table('merchant_deposit_requests')->where('merchant_id',$merchant)->whereIn('merchant_transaction_id',$ids)
                ->get(['merchant_transaction_id','expires_at'])->keyBy('merchant_transaction_id');
            foreach ($rows as $tx) {
                $tx->payment_state='legacy_unverified';
                $tx->received='Unknown'; $tx->receipts=null;
                $request=$requests->get($tx->id);
                $asset=CurrencyService::curencyForTronBlockchain($tx->currency??'');
                if (!$request || !isset(MerchantBalancePolicy::assets($tx->network)[$asset])) continue;
                try {
                    $progress=MerchantDepositProgress::response(MerchantDepositProgress::units($tx,$asset,$request->expires_at));
                    $tx->payment_state=$progress['payment_status']; $tx->received=$progress['received_amount']; $tx->receipts=$progress['receipt_count'];
                    if (!in_array((int)$tx->status,[1,2],true) || ((int)$tx->status===2)!==in_array($tx->payment_state,['paid','overpaid'],true)) $tx->payment_state='review_required';
                } catch (Throwable) { $tx->payment_state='review_required'; }
            }
        } else {
            $requests=DB::table('merchant_payout_requests')->where('merchant_id',$merchant)->whereIn('merchant_transaction_id',$ids)
                ->get(['id','merchant_transaction_id','merchant_id','state','reservation_id','broadcast_claimed_at','failure_code'])->keyBy('merchant_transaction_id');
            foreach ($rows as $tx) {
                $r=$requests->get($tx->id);
                $tx->payment_state='legacy_'.(\App\Http\Enums\MerchantTransactionStatusEnum::tryFrom((int)$tx->status)?->label()??'unknown');
                $tx->tx_hash=null;
                if ($r) {
                    $response=MerchantPayoutRequests::response($r);
                    $tx->payment_state=$response['status']; $tx->tx_hash=$response['txHash'];
                }
            }
        }
        return $rows;
    }

    public function fees(int $merchant)
    {
        return DB::table('merchant_fee_entries as e')->join('merchant_fee_accounts as a','a.id','=','e.fee_account_id')
            ->leftJoin('merchant_fee_batches as b',fn($j)=>$j->on('b.id','=','e.fee_batch_id')->on('b.merchant_id','=','a.merchant_id'))
            ->where('a.merchant_id',$merchant)->orderByDesc('e.id')
            ->paginate(25,['e.id','e.classification','e.rate_bps','e.base_units','e.fee_units','e.state','e.created_at','a.network','a.asset','a.decimals','b.state as batch_state'])->withQueryString();
    }

    public function funding(int $merchant)
    {
        return DB::table('merchant_funding_requests as r')->leftJoin('merchant_funding_transfers as t','t.funding_request_id','=','r.id')
            ->leftJoin('outgoing_transfer_attempts as o',fn($j)=>$j->on('o.id','=','t.id')->on('o.merchant_id','=','r.merchant_id'))
            ->where('r.merchant_id',$merchant)->orderByDesc('r.created_at')->orderByDesc('r.id')
            ->paginate(25,['r.id','r.network','r.asset','r.amount_units','r.kind','r.state','r.created_at','t.id as transfer_id','o.status as transfer_status',
                DB::raw('CASE WHEN t.broadcast_claimed_at IS NOT NULL THEN o.tx_hash ELSE NULL END AS tx_hash')])->withQueryString();
    }

    public function ledger(int $merchant)
    {
        return DB::table('merchant_ledger_entries')->where('merchant_id',$merchant)->orderByDesc('id')
            ->paginate(25,['id','network','asset','direction','component','classification','amount_units','tx_hash','block_number','created_at'])->withQueryString();
    }
}
