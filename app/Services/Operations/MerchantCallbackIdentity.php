<?php

namespace App\Services\Operations;

use Illuminate\Support\Facades\DB;

/** Validate outbox identity before selecting a destination or performing any HTTP. */
final class MerchantCallbackIdentity
{
    private static function sameId(mixed $value,mixed $expected): bool
    {
        return (is_int($value)||is_string($value)) && (string)$value===(string)$expected;
    }

    private static function sameField(mixed $value,mixed $expected): bool
    {
        return $expected===null ? $value===null : self::sameId($value,$expected);
    }

    private static function payload(object $row): ?array
    {
        $p=json_decode($row->payload,true,512);
        return is_array($p) && ($p['event_id']??null)===$row->id && ($p['event']??null)===$row->event?$p:null;
    }

    public static function live(object $row): bool
    {
        $p=self::payload($row);
        if (!$p || array_key_exists('sandbox',$p) || !self::sameId($p['merchant_id']??null,$row->merchant_id)
            || !self::sameId($p['id']??null,$row->merchant_transaction_id)) return false;
        $tx=DB::table('merchant_transactions')->where('merchant_id',$row->merchant_id)
            ->where('id',$row->merchant_transaction_id)->first();
        if (!$tx || ($p['network']??null)!==$tx->network
            || !array_key_exists('merchant_system_transaction_id',$p)
            || !array_key_exists('merchant_system_user_id',$p)
            || !self::sameField($p['merchant_system_transaction_id'],$tx->merchant_system_transaction_id)
            || !self::sameField($p['merchant_system_user_id'],$tx->merchant_system_user_id)) return false;
        return match((int)$tx->type_transactions) {
            1=>in_array($row->event,['deposit.received','deposit.confirmed'],true),
            2=>in_array($row->event,['withdraw.confirmed','withdraw.failed'],true),
            default=>false,
        };
    }

    public static function sandbox(object $row): bool
    {
        $p=self::payload($row);
        if (!$p || ($p['sandbox']??null)!==true || !array_key_exists('txHash',$p) || $p['txHash']!==null
            || ($p['operation_id']??null)!==$row->sandbox_transaction_id) return false;
        $tx=DB::table('merchant_sandbox_transactions')->where('merchant_id',$row->merchant_id)
            ->where('id',$row->sandbox_transaction_id)->first();
        return $tx && in_array($tx->type,['deposit','withdraw'],true) && in_array($tx->status,['successful','cancelled'],true)
            && $row->event==='sandbox.'.$tx->type.'.'.$tx->status
            && ($p['status']??null)===$tx->status && ($p['network']??null)===$tx->network
            && ($p['currency']??null)===$tx->currency && ($p['transaction_id']??null)===$tx->transaction_id
            && self::sameId($p['user_id']??null,$tx->user_id);
    }
}
