<?php

namespace App\Services\Operations\Balances;

use App\Services\Operations\Sweep\MerchantSweepWallets;
use Illuminate\Support\Facades\DB;

final class MerchantBalancePolicy
{
    public static function assets(string $network): array
    {
        return match($network) {
            'ethereum'=>['ETH'=>18,'USDT'=>6,'USDC'=>6],
            'tron'=>['TRX'=>6,'USDT'=>6],
            default=>[],
        };
    }

    public static function native(string $network): string
    {
        return match($network) {'ethereum'=>'ETH','tron'=>'TRX',default=>throw new \InvalidArgumentException('Unsupported network.')};
    }

    public static function refreshEnabled(): bool
    {
        return config('merchant_processing.enabled')===true && config('merchant_processing.balance_refresh')===true;
    }

    public static function reservationEnabled(): bool
    {
        return config('merchant_processing.enabled')===true && config('merchant_processing.payout_reservations')===true;
    }

    public static function snapshotSeconds(): int
    {
        return max(30,min(900,(int)config('merchant_processing.balance_snapshot_seconds',120)));
    }

    /** Caller locks merchant then wallet; ambiguity across all wallet types fails closed. */
    public static function wallet(int $merchantId,int $walletId): ?object
    {
        $merchant=DB::table('merchants')->where('id',$merchantId)->lockForUpdate()->first(['id','status']);
        if (!$merchant || (int)$merchant->status!==2) return null;
        $wallet=DB::table('merchant_wallets')->where('id',$walletId)->lockForUpdate()->first(['id','merchant_id','network','number','status']);
        if (!$wallet || (int)$wallet->merchant_id!==$merchantId || !in_array((int)$wallet->status,[1,2,3],true)
            || !self::assets($wallet->network)) return null;
        $wallet->address=MerchantSweepWallets::uniqueAddress($wallet);
        if (!$wallet->address) return null;
        if ((int)$wallet->status!==1 && DB::table('merchant_wallets')->where('merchant_id',$merchantId)
            ->where('network',$wallet->network)->where('status',$wallet->status)->count()!==1) return null;
        return $wallet;
    }
}
