<?php
namespace App\Services\Operations\Ledger;

use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\RecipientAddress;
use App\Services\Operations\OutgoingPreflight;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class MerchantLedgerPolicy
{
    public static function enabled(): bool
    {
        return config('merchant_processing.enabled')===true && config('merchant_processing.financial_ledger')===true;
    }

    public static function matches(object $wallet,object $row): bool
    {
        return (int)$wallet->id===(int)$row->wallet_id && (int)$wallet->merchant_id===(int)$row->merchant_id
            && $wallet->network===$row->network && $wallet->address===$row->address && (int)$wallet->status===(int)$row->wallet_role;
    }

    public static function opening(object $wallet): ?object
    {
        $row=DB::table('merchant_ledger_openings')->where('wallet_id',$wallet->id)->lockForUpdate()->first();
        return $row && self::matches($wallet,$row)?$row:null;
    }

    public static function noPending(object $wallet): bool
    {
        return !DB::table('outgoing_transfer_attempts')->where(function ($q) use ($wallet) {
            $q->where(fn($q)=>$q->where('wallet_type','merchant_wallet')->where('wallet_id',$wallet->id))
                ->orWhere(fn($q)=>$q->where('network',$wallet->network)
                    ->whereRaw($wallet->network==='ethereum'?'LOWER(sender) = ?':'HEX(sender) = HEX(?)',[$wallet->address]));
        })->where(fn($q)=>$q->whereNotNull('active_sender')->orWhereNotIn('status',['confirmed','failed']))->exists()
            && !DB::table('merchant_payout_reservations')->where('wallet_id',$wallet->id)->whereIn('state',['held','attached','review'])->exists();
    }

    public static function unitsJson(string $json,string $network): array
    {
        $data=json_decode($json,true,512,JSON_THROW_ON_ERROR);
        $assets=MerchantBalancePolicy::assets($network);
        if (!is_array($data) || count($data)!==count($assets)) throw new RuntimeException('Invalid ledger balances.');
        $out=[];
        foreach ($assets as $asset=>$d) $out[$asset]=OutgoingPreflight::integer($data[$asset]??null);
        return $out;
    }

    public static function fingerprint(array $value): string
    {
        return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR));
    }
}
