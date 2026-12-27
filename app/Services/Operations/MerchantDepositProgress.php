<?php

namespace App\Services\Operations;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Credit rows are authoritative; this projection never reads/spends wallet balances. */
final class MerchantDepositProgress
{
    public static function units(object $tx, string $asset, ?string $expiresAt, bool $lock = false): array
    {
        $decimals = $asset === 'ETH' ? 18 : 6;
        $expected = TransferEvidence::units((string) $tx->sum, $decimals);
        if ($expected === null || $expected === '0' || strlen($expected) > 78) {
            throw new RuntimeException('Invalid requested amount.');
        }
        $total = '0';
        $count = 0;
        $late = 0;
        $credits = DB::table('incoming_transfer_credits as c')
            ->join('incoming_transfer_events as e', 'e.id', '=', 'c.incoming_transfer_event_id')
            ->where('c.merchant_transaction_id', $tx->id)
            ->select('c.*', 'e.created_at as observed_at', 'e.status as event_status',
                'e.amount_units as observed_units', 'e.asset as observed_asset',
                'e.decimals as observed_decimals', 'e.network as observed_network', 'e.recipient as observed_recipient')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get();
        foreach ($credits as $credit) {
            if ($credit->wallet_type !== 'merchant' || (int) $credit->merchant_id !== (int) $tx->merchant_id
                || $credit->network !== $tx->network || $credit->asset !== $asset
                || (int) $credit->decimals !== $decimals || $credit->event_status !== 'credited'
                || $credit->observed_asset !== $asset || (int) $credit->observed_decimals !== $decimals
                || $credit->observed_network !== $tx->network
                || !IncomingCreditService::addressMatches($tx->network, $tx->wallet_to, $credit->observed_recipient)
                || $credit->amount_units !== $credit->observed_units
                || !preg_match('/^[1-9][0-9]{0,77}$/D', $credit->amount_units)) {
                throw new RuntimeException('Deposit credit evidence inconsistent.');
            }
            $total = OutgoingPreflight::add($total, $credit->amount_units);
            if (strlen($total) > 78) {
                throw new RuntimeException('Deposit amount exceeds supported range.');
            }
            ++$count;
            if ($expiresAt !== null && Carbon::parse($credit->observed_at)->gt(Carbon::parse($expiresAt))) {
                ++$late;
            }
        }
        $state = $total === '0'
            ? ($expiresAt !== null && now()->gte(Carbon::parse($expiresAt)) ? 'expired' : 'pending')
            : (!OutgoingPreflight::sufficient($total, $expected) ? 'partially_paid'
                : ($total === $expected ? 'paid' : 'overpaid'));

        return ['expected_units' => $expected, 'received_units' => $total, 'decimals' => $decimals,
            'receipt_count' => $count, 'late_observed_count' => $late, 'payment_status' => $state,
            'expires_at' => $expiresAt];
    }

    public static function response(array $progress): array
    {
        return [
            'requested_amount' => WalletBalanceSnapshot::decimal($progress['expected_units'], $progress['decimals']),
            'received_amount' => WalletBalanceSnapshot::decimal($progress['received_units'], $progress['decimals']),
            'payment_status' => $progress['payment_status'],
            'receipt_count' => $progress['receipt_count'],
            'late_observed_count' => $progress['late_observed_count'],
            'expires_at' => $progress['expires_at'] === null ? null : Carbon::parse($progress['expires_at'])->utc()->toIso8601String(),
        ];
    }
}
