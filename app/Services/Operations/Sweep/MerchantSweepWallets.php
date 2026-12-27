<?php

namespace App\Services\Operations\Sweep;

use App\Services\Operations\RecipientAddress;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Resolve only matching owned wallets; never load signing keys. */
final class MerchantSweepWallets
{
    public static function addressQuery(string $table, string $network, string $address): Builder
    {
        $query = DB::table($table)->where('network', $network);
        return $network === 'ethereum'
            ? $query->whereRaw('LOWER(number) = ?', [strtolower($address)])
            : $query->where('number', $address)->whereRaw('HEX(number) = HEX(?)', [$address]);
    }

    public static function uniqueAddress(object $wallet, bool $lock = true): ?string
    {
        $address = RecipientAddress::canonical($wallet->network, $wallet->number);
        if ($address === null) return null;
        $matches = self::addressQuery('merchant_wallets', $wallet->network, $address)
            ->when($lock, fn ($q) => $q->lockForUpdate())->get(['id']);
        if ($matches->count() !== 1 || (int) $matches->first()->id !== (int) $wallet->id
            || self::addressQuery('wallets', $wallet->network, $address)->when($lock, fn ($q) => $q->lockForUpdate())->first(['id'])) return null;
        return $address;
    }
}
