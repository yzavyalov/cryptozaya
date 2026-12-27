<?php

namespace App\Services\Merchants;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Server-side membership, never an address or owner supplied by the browser. */
final class MerchantFinanceAccess
{
    public static function member(int $userId,int $merchantId): object
    {
        return DB::table('merchants as m')->join('merchant_user as u','u.merchant_id','=','m.id')
            ->where('m.id',$merchantId)->where('u.user_id',$userId)
            ->first(['m.id','m.name','m.status']) ?? abort(404);
    }

    /** Caller holds the merchant lock. Null is reserved for existing trusted CLI/workers. */
    public static function assertLocked(?int $userId,int $merchantId): void
    {
        if ($userId===null) return;
        if (DB::transactionLevel()===0 || !DB::table('merchant_user')->where('merchant_id',$merchantId)
            ->where('user_id',$userId)->lockForUpdate()->first(['id'])) throw new RuntimeException('Merchant membership unavailable.');
    }
}
