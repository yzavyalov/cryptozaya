<?php

namespace App\Services\Operations\Fees;

use App\Services\Operations\RecipientAddress;
use App\Services\Operations\TransferEvidence;
use App\Services\Operations\Sweep\MerchantSweepWallets;
use Illuminate\Support\Facades\DB;

final class MerchantFeePolicy
{
    private static function floor(string $key): ?string
    {
        $v=config('merchant_processing.'.$key);
        return (is_string($v)||is_int($v)) && preg_match('/^[1-9][0-9]{0,17}$/D',(string)$v) ? (string)$v:null;
    }

    public static function eventFloor(): ?string { return self::floor('fee_first_event_id'); }
    public static function creditFloor(): ?string { return self::floor('fee_first_credit_id'); }

    public static function enabled(): bool
    {
        return config('merchant_processing.enabled')===true && config('merchant_processing.fee_accrual')===true
            && self::eventFloor()!==null && self::creditFloor()!==null;
    }

    public static function planningEnabled(): bool
    {
        return self::enabled() && config('merchant_processing.fee_planning')===true;
    }

    public static function serviceAddress(string $network): ?string
    {
        if (!in_array($network,['ethereum','tron'],true)) return null;
        $address=config('merchant_processing.fee_wallets.'.$network);
        if (!is_string($address)) return null;
        $canonical=RecipientAddress::canonical($network,$address);
        if ($network==='tron' && $canonical!==null && TransferEvidence::tronAddress($canonical)==='41'.str_repeat('0',40)) return null;
        return $canonical;
    }

    public static function supported(string $network,string $asset,int $decimals): bool
    {
        return in_array($asset,match($network){'ethereum'=>['ETH','USDT','USDC'],'tron'=>['TRX','USDT'],default=>[]},true)
            && $decimals===($asset==='ETH'?18:6);
    }

    /** Caller locks merchant then wallet before modifying fee accounting. */
    public static function mainWallet(int $merchantId,int $walletId,string $network,string $address): ?object
    {
        $merchant=DB::table('merchants')->where('id',$merchantId)->lockForUpdate()->first(['id','status']);
        if (!$merchant || (int)$merchant->status!==2) return null;
        $wallet=DB::table('merchant_wallets')->where('id',$walletId)->lockForUpdate()->first(['id','merchant_id','network','number','status']);
        if (!$wallet || (int)$wallet->merchant_id!==$merchantId || $wallet->network!==$network || (int)$wallet->status!==3
            || MerchantSweepWallets::uniqueAddress($wallet)!==$address) return null;
        $mains=DB::table('merchant_wallets')->where('merchant_id',$merchantId)->where('network',$network)->where('status',3)->lockForUpdate()->get(['id']);
        return $mains->count()===1 && (int)$mains->first()->id===$walletId ? $wallet:null;
    }
}
