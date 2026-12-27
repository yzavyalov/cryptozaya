<?php
namespace App\Services\Operations\Funding;

use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\Fees\MerchantFeePolicy;
use App\Services\Operations\Fees\MerchantFeeLiabilities;
use App\Services\Operations\Ledger\MerchantLedgerPolicy;
use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\TransferForm;
use App\Services\Operations\TransferEvidence;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class MerchantFundingPolicy
{
    public static function enabled(): bool
    {
        return MerchantFeePolicy::enabled() && MerchantLedgerPolicy::enabled()
            && config('merchant_processing.funding_planning')===true;
    }

    public static function executionEnabled(): bool
    {
        return self::enabled() && config('merchant_processing.funding_execution')===true;
    }

    /** Caller holds the transaction. Never accept a payer-supplied recipient address. */
    public static function wallets(int $merchant,string $network): array
    {
        if (!MerchantBalancePolicy::assets($network)) throw new RuntimeException('Unsupported network.');
        $owner=DB::table('merchants')->where('id',$merchant)->lockForUpdate()->first(['id','status']);
        if (!$owner || (int)$owner->status!==2) throw new RuntimeException('Merchant unavailable.');
        $rows=DB::table('merchant_wallets')->where('merchant_id',$merchant)->where('network',$network)
            ->whereIn('status',[2,3])->orderBy('id')->lockForUpdate()->get(['id','status']);
        if ($rows->count()!==2 || $rows->where('status',3)->count()!==1 || $rows->where('status',2)->count()!==1)
            throw new RuntimeException('Exactly one main and one payout wallet required.');
        $main=MerchantBalancePolicy::wallet($merchant,(int)$rows->where('status',3)->first()->id);
        $payout=MerchantBalancePolicy::wallet($merchant,(int)$rows->where('status',2)->first()->id);
        $service=MerchantFeePolicy::serviceAddress($network);
        if (!$main || !$payout || $service===null || $main->address===$payout->address || MerchantFeeLiabilities::applies($payout)
            || in_array($service,[$main->address,$payout->address],true))
            throw new RuntimeException('Funding wallet identity unavailable.');
        return [$main,$payout];
    }

    public static function identity(object $row,array $wallets): bool
    {
        [$main,$payout]=$wallets;
        return (int)$row->merchant_id===(int)$main->merchant_id && $row->network===$main->network
            && (int)$row->main_wallet_id===(int)$main->id && (int)$row->payout_wallet_id===(int)$payout->id
            && $row->main_address===$main->address && $row->payout_address===$payout->address;
    }

    public static function units(string $network,string $asset,string $amount,string $recipient): string
    {
        TransferForm::validate($network,$asset,$amount,$recipient);
        return OutgoingPreflight::integer(TransferEvidence::units($amount,MerchantBalancePolicy::assets($network)[$asset]));
    }

    public static function lockKey(object $row): string
    {
        return hash('sha256',$row->network.':'.$row->main_address);
    }

    /** Fence detects any journal added or finalized across an RPC. */
    public static function fence(object $wallet,?string $own=null): string
    {
        $base=DB::table('outgoing_transfer_attempts')->where(function ($q) use ($wallet) {
            $q->where(fn($q)=>$q->where('wallet_type','merchant_wallet')->where('wallet_id',$wallet->id))
                ->orWhere(fn($q)=>$q->where('network',$wallet->network)->whereRaw(
                    $wallet->network==='ethereum'?'LOWER(sender) = ?':'HEX(sender) = HEX(?)',[$wallet->address]));
        });
        if ((clone $base)->when($own!==null,fn($q)=>$q->where('id','<>',$own))
            ->where(fn($q)=>$q->whereNotNull('active_sender')->orWhereNotIn('status',['confirmed','failed']))->exists())
            throw new RuntimeException('Sender has unresolved outgoing transfer.');
        return (string)$base->count();
    }
}
