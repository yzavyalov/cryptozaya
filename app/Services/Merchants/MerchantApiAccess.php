<?php

namespace App\Services\Merchants;

use App\Models\Merchant;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Recheck the middleware identity inside the transaction that uses it. */
final class MerchantApiAccess
{
    public static function locked(mixed $identity,bool $sandbox=false): ?Merchant
    {
        if (DB::transactionLevel()===0) throw new RuntimeException('Merchant identity lock requires a transaction.');
        if (!($identity instanceof Merchant) || !is_string($identity->token)
            || !preg_match('/^[a-f0-9]{64}$/D',$identity->token)) return null;
        $current=Merchant::whereKey($identity->id)->lockForUpdate()->first();
        if (!$current || !in_array((int)$current->status,$sandbox?[1,2]:[2],true)
            || !is_string($current->token) || !hash_equals($current->token,$identity->token)) return null;
        return $current;
    }

    /** Cabinet sandbox requests do not require a bearer token. Only a trusted server actor may use this path. */
    public static function lockedCabinet(int $merchantId,int $userId): ?Merchant
    {
        if (DB::transactionLevel()===0) throw new RuntimeException('Merchant identity lock requires a transaction.');
        $current=Merchant::whereKey($merchantId)->lockForUpdate()->first();
        if (!$current || !in_array((int)$current->status,[1,2],true)) return null;
        return DB::table('merchant_user')->where('merchant_id',$merchantId)->where('user_id',$userId)
            ->lockForUpdate()->first(['id'])?$current:null;
    }
}
