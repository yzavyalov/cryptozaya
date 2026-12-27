<?php
namespace App\Services\Operations\Payouts;

use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\Fees\MerchantFeeLiabilities;
use App\Services\Operations\Ledger\MerchantLedgerPolicy;
use App\Services\Operations\Funding\MerchantFundingPolicy;
use App\Services\Operations\RecipientAddress;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class MerchantPayoutPolicy
{
    /** No new payouts without explicitly enabled durable accounting. */
    public static function enabled(): bool
    {
        return MerchantBalancePolicy::reservationEnabled() && MerchantLedgerPolicy::enabled()
            && config('merchant_processing.payout_intake')===true;
    }

    public static function executionEnabled(): bool
    {
        return self::enabled() && config('merchant_processing.payout_execution')===true;
    }

    public static function broadcastEnabled(): bool
    {
        return self::executionEnabled() && config('merchant_processing.payout_broadcast')===true;
    }

    /** Stopping intake/execution must not prevent reconciliation of a claimed payment. */
    public static function recoveryEnabled(): bool
    {
        return MerchantLedgerPolicy::enabled() && \Illuminate\Support\Facades\Schema::hasTable('merchant_payout_requests');
    }

    /** Caller holds a database transaction; lock order merchant, wallet, request. */
    public static function wallet(int $merchantId,int $walletId): object
    {
        $w=MerchantBalancePolicy::wallet($merchantId,$walletId);
        if (!$w || (int)$w->status!==2 || MerchantFeeLiabilities::applies($w) || !MerchantLedgerPolicy::opening($w))
            throw new RuntimeException('Payout wallet or approved opening unavailable.');
        return $w;
    }

    public static function matches(object $r,object $wallet): bool
    {
        return (int)$r->merchant_id===(int)$wallet->merchant_id && (int)$r->wallet_id===(int)$wallet->id
            && $r->network===$wallet->network && $r->sender===$wallet->address;
    }

    public static function fence(object $wallet,?string $own=null): string
    {
        return MerchantFundingPolicy::fence($wallet,$own);
    }

    public static function lockKey(object $r): string
    {
        return RecipientAddress::key($r->network,$r->sender);
    }
}
