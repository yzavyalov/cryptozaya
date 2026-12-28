<?php

namespace App\Services\Operations;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Applies independently verified events only. No signing, sending or available balance changes. */
final class MerchantDepositProcessor
{
    private function addressQuery(string $table, string $network, string $address): Builder
    {
        $q = DB::table($table)->where('network', $network);
        return $network === 'ethereum'
            ? $q->whereRaw('LOWER(number) = ?', [strtolower($address)])
            : $q->where('number', $address)->whereRaw('HEX(number) = HEX(?)', [$address]);
    }

    public function process(int $eventId, ?int $explicitTransactionId = null): string
    {
        return DB::transaction(function () use ($eventId, $explicitTransactionId) {
            $event = DB::table('incoming_transfer_events')->where('id', $eventId)->lockForUpdate()->first();
            if (!$event) return 'review';
            if (!in_array($event->network, ['tron', 'ethereum'], true)) return 'review';
            // Acquire the network boundary BEFORE locking the credit lookup.
            // Missing unique-index entries can take gap locks in InnoDB. A
            // worker waiting on the boundary must not hold that credit gap.
            $boundary = DB::table('crypto_scan_boundaries')->where('network', $event->network)->lockForUpdate()->first();
            $existing = DB::table('incoming_transfer_credits')->where('incoming_transfer_event_id', $eventId)->lockForUpdate()->first();
            if ($existing) {
                return $event->status === 'credited' && $existing->wallet_type === 'merchant'
                    && $existing->merchant_transaction_id !== null
                    && ($explicitTransactionId === null || (int) $existing->merchant_transaction_id === $explicitTransactionId)
                    ? 'already_credited' : 'review';
            }
            if ($event->status !== 'verified') return $event->status === 'observed' ? 'retry' : 'review';
            if (!$boundary || (int) $boundary->first_credit_block <= 0) return 'retry';
            if (!CreditBoundary::allows($event->network, (int) $event->block_number, (int) $boundary->first_credit_block)) return 'review';

            $validAssets = $event->network === 'tron' ? ['TRX', 'USDT'] : ['ETH', 'USDT', 'USDC'];
            if (!in_array($event->asset, $validAssets, true)
                || (int) $event->decimals !== ($event->asset === 'ETH' ? 18 : 6)
                || !preg_match('/^[1-9][0-9]{0,77}$/D', $event->amount_units)
                || strlen(TransferEvidence::decimalHex($event->amount_units)) > 64
                || RecipientAddress::canonical($event->network, $event->recipient) === null
                || RecipientAddress::canonical($event->network, $event->sender) === null) return 'review';

            $wallets = $this->addressQuery('merchant_wallets', $event->network, $event->recipient)->lockForUpdate()->get();
            if ($wallets->count() !== 1 || $this->addressQuery('wallets', $event->network, $event->recipient)->lockForUpdate()->first()) return 'review';
            $wallet = $wallets->first();
            if ((int) $wallet->status !== 1 || $wallet->merchant_transaction_id === null || $wallet->merchant_user_id === null) return 'review';

            // Gas funding or other internal transfers must not become customer deposits.
            // Cross-merchant wallet transfers are deliberately reviewed as well.
            if ($this->addressQuery('merchant_wallets', $event->network, $event->sender)->lockForUpdate()->first()) return 'review';

            $orders = DB::table('merchant_transactions')
                ->where('merchant_id', $wallet->merchant_id)->where('type_transactions', 1)
                ->where('network', $event->network)->where('merchant_system_transaction_id', $wallet->merchant_transaction_id)
                ->lockForUpdate()->get();
            if ($orders->count() !== 1) return 'review';
            $tx = $orders->first();
            if (($explicitTransactionId !== null && (int) $tx->id !== $explicitTransactionId)
                || !in_array((int) $tx->status, [1, 2], true)
                || !IncomingCreditService::addressMatches($event->network, $tx->wallet_to, $event->recipient)
                || (string) $tx->merchant_system_transaction_id !== (string) $wallet->merchant_transaction_id
                || (string) $tx->merchant_system_user_id !== (string) $wallet->merchant_user_id) return 'review';
            $request = DB::table('merchant_deposit_requests')->where('merchant_id', $wallet->merchant_id)
                ->where('merchant_transaction_id', $tx->id)->lockForUpdate()->first();
            if (!$request) return 'review'; // Never infer historical order ownership.
            $currency = DB::table('currencies')->where('id', $tx->currency_id)->first();
            if (!$currency || $currency->network !== $event->network
                || CurrencyService::curencyForTronBlockchain($currency->name) !== $event->asset) return 'review';

            $before = MerchantDepositProgress::units($tx, $event->asset, $request->expires_at, true);
            $wasPaid = in_array($before['payment_status'], ['paid', 'overpaid'], true);
            // Old paid rows without a verified credit, or inconsistent historical statuses, need operator review.
            if (((int) $tx->status === 2) !== $wasPaid) return 'review';

            DB::table('incoming_transfer_credits')->insert([
                'incoming_transfer_event_id' => $eventId, 'wallet_type' => 'merchant', 'wallet_id' => $wallet->id,
                'user_id' => null, 'merchant_id' => $wallet->merchant_id, 'merchant_transaction_id' => $tx->id,
                'network' => $event->network, 'asset' => $event->asset, 'amount_units' => $event->amount_units,
                'decimals' => $event->decimals, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('incoming_transfer_events')->where('id', $eventId)->update(['status' => 'credited', 'updated_at' => now()]);
            $after = MerchantDepositProgress::units($tx, $event->asset, $request->expires_at, true);
            $isPaid = in_array($after['payment_status'], ['paid', 'overpaid'], true);
            DB::table('merchant_transactions')->where('id', $tx->id)->update([
                'status' => $isPaid ? 2 : 1,
                'wallet_from' => $tx->wallet_from ?: $event->sender,
                'updated_at' => now(),
            ]);

            $amount = WalletBalanceSnapshot::decimal($event->amount_units, (int) $event->decimals);
            $details = MerchantDepositProgress::response($after) + [
                'receipt_event_id' => (string) $eventId, 'receipt_amount' => $amount,
                'observed_after_expiry' => $request->expires_at !== null
                    && Carbon::parse($event->created_at)->gt(Carbon::parse($request->expires_at)),
            ];
            $outbox = app(MerchantCallbackOutbox::class);
            $outbox->enqueue($tx, 'deposit.received', $event->tx_hash, $amount, $event->asset, $eventId, $details);
            if (!$wasPaid && $isPaid) {
                $outbox->enqueue($tx, 'deposit.confirmed', $event->tx_hash,
                    $details['received_amount'], $event->asset, 0, $details);
            }
            return 'credited';
        }, 3);
    }
}
