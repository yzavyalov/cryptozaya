<?php

namespace App\Services\Operations\Sweep;

use App\Services\Operations\CreditBoundary;
use App\Services\Operations\CurrencyService;
use App\Services\Operations\IncomingCreditService;
use App\Services\Operations\MerchantDepositProgress;
use App\Services\Operations\TransferForm;
use App\Services\Operations\WalletBalanceSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Immutable reservation of verified customer receipts; no RPC or broadcasting. */
final class MerchantSweepPlanner
{
    public static function floor(): ?string
    {
        $value = config('merchant_processing.sweep_first_credit_id');
        if (!(is_int($value) || is_string($value)) || !preg_match('/^[1-9][0-9]{0,17}$/D', (string) $value)) return null;
        return (string) $value;
    }

    private function credits(int $walletId, string $floor)
    {
        return DB::table('incoming_transfer_credits as c')
            ->where('c.wallet_type', 'merchant')->where('c.wallet_id', $walletId)->where('c.id', '>=', $floor)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('merchant_sweep_receipts as r')
                ->whereColumn('r.incoming_transfer_credit_id', 'c.id'));
    }

    public function plan(int $creditId): string
    {
        $floor = self::floor();
        if (!config('merchant_processing.sweep_planning') || $floor === null) return 'retry';

        // Discover the source identity without a financial lock; validate again inside the transaction.
        $seed = DB::table('incoming_transfer_credits')->where('id', $creditId)->first();
        if (!$seed || $seed->wallet_type !== 'merchant' || (int) $seed->id < (int) $floor) return 'review';

        return DB::transaction(function () use ($seed, $creditId, $floor) {
            $boundary = DB::table('crypto_scan_boundaries')->where('network', $seed->network)->lockForUpdate()->first();
            if (!$boundary || (int) $boundary->first_credit_block <= 0) return 'retry';

            $merchant = DB::table('merchants')->where('id', $seed->merchant_id)->lockForUpdate()->first(['id', 'status']);
            if (!$merchant || (int) $merchant->status !== 2) return 'review';
            $wallet = DB::table('merchant_wallets')->where('id', $seed->wallet_id)->lockForUpdate()
                ->first(['id', 'merchant_id', 'network', 'number', 'status', 'merchant_transaction_id', 'merchant_user_id']);
            if (!$wallet || (int) $wallet->status !== 1 || (int) $wallet->merchant_id !== (int) $seed->merchant_id
                || $wallet->network !== $seed->network) return 'review';
            if (DB::table('merchant_sweep_receipts')->where('incoming_transfer_credit_id', $creditId)->lockForUpdate()->first()) return 'done';
            if (DB::table('merchant_sweep_batches')->where('active_wallet_id', $wallet->id)->lockForUpdate()->first()) return 'retry';

            $source = MerchantSweepWallets::uniqueAddress($wallet);
            if ($source === null) return 'review';
            $mains = DB::table('merchant_wallets')->where('merchant_id', $wallet->merchant_id)
                ->where('network', $wallet->network)->where('status', 3)->lockForUpdate()
                ->get(['id', 'merchant_id', 'network', 'number', 'status']);
            if ($mains->isEmpty()) return 'retry';
            if ($mains->count() !== 1) return 'review';
            $main = $mains->first();
            $destination = MerchantSweepWallets::uniqueAddress($main);
            if ($destination === null || $destination === $source) return 'review';

            $order = DB::table('merchant_transactions')->where('id', $seed->merchant_transaction_id)
                ->where('merchant_id', $wallet->merchant_id)->where('type_transactions', 1)->lockForUpdate()->first();
            if (!$order || $order->network !== $wallet->network || !in_array((int) $order->status, [1,2], true)
                || !IncomingCreditService::addressMatches($wallet->network, $source, $order->wallet_to)
                || (string) $order->merchant_system_transaction_id !== (string) $wallet->merchant_transaction_id
                || (string) $order->merchant_system_user_id !== (string) $wallet->merchant_user_id) return 'review';

            $request = DB::table('merchant_deposit_requests')->where('merchant_transaction_id', $order->id)
                ->where('merchant_id', $wallet->merchant_id)->lockForUpdate()->first();
            if (!$request) return 'review';
            $currency = DB::table('currencies')->where('id', $order->currency_id)->first();
            if (!$currency || $currency->network !== $wallet->network) return 'review';
            $asset = CurrencyService::curencyForTronBlockchain($currency->name);
            $decimals = $asset === 'ETH' ? 18 : 6;
            if ($asset === null || $seed->asset !== $asset) return 'review';

            $progress = MerchantDepositProgress::units($order, $asset, $request->expires_at, true);
            if (((int) $order->status === 2) !== in_array($progress['payment_status'], ['paid','overpaid'], true)) return 'review';

            // A historical/unreserved credit on this source cannot be silently ignored.
            // It requires an explicit migration/reconciliation decision before collection.
            if (DB::table('incoming_transfer_credits as c')->where('c.wallet_type', 'merchant')
                ->where('c.wallet_id', $wallet->id)->where('c.id', '<', $floor)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('merchant_sweep_receipts as r')
                    ->whereColumn('r.incoming_transfer_credit_id', 'c.id'))->exists()) return 'review';

            $credits = $this->credits((int) $wallet->id, $floor)->orderBy('c.id')->limit(500)
                ->lockForUpdate()->get(['c.*']);
            if ($credits->isEmpty()) return 'retry';
            $principal = '0';
            foreach ($credits as $credit) {
                $event = DB::table('incoming_transfer_events')->where('id', $credit->incoming_transfer_event_id)->lockForUpdate()->first();
                if (!$event || $event->status !== 'credited' || $event->network !== $wallet->network || $event->asset !== $asset
                    || (int) $event->decimals !== $decimals || $event->amount_units !== $credit->amount_units
                    || !IncomingCreditService::addressMatches($wallet->network, $source, $event->recipient)
                    || !CreditBoundary::allows($wallet->network, (int) $event->block_number, (int) $boundary->first_credit_block)
                    || (int) $credit->merchant_id !== (int) $wallet->merchant_id
                    || (int) $credit->merchant_transaction_id !== (int) $order->id
                    || $credit->network !== $wallet->network || $credit->asset !== $asset
                    || (int) $credit->decimals !== $decimals || $credit->user_id !== null
                    || !preg_match('/^[1-9][0-9]{0,77}$/D', $credit->amount_units)
                    || MerchantSweepWallets::addressQuery('merchant_wallets', $wallet->network, $event->sender)->lockForUpdate()->first(['id'])) return 'review';
                $principal = ExactUnits::add($principal, $credit->amount_units);
            }
            try {
                TransferForm::validate($wallet->network, $asset, WalletBalanceSnapshot::decimal($principal, $decimals), $destination);
            } catch (\InvalidArgumentException) {
                return 'review';
            }

            $id = (string) Str::uuid();
            DB::table('merchant_sweep_batches')->insert([
                'id' => $id, 'merchant_id' => $wallet->merchant_id, 'merchant_transaction_id' => $order->id,
                'source_wallet_id' => $wallet->id, 'main_wallet_id' => $main->id, 'active_wallet_id' => $wallet->id,
                'network' => $wallet->network, 'asset' => $asset, 'decimals' => $decimals,
                'source_address' => $source, 'main_address' => $destination, 'principal_units' => $principal,
                'receipt_count' => $credits->count(), 'state' => 'planned', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $rows = [];
            foreach ($credits as $credit) {
                $rows[] = ['incoming_transfer_credit_id' => $credit->id, 'sweep_batch_id' => $id,
                    'amount_units' => $credit->amount_units, 'created_at' => now(), 'updated_at' => now()];
            }
            // Small chunks also support SQLite's statement variable limit.
            foreach (array_chunk($rows, 100) as $chunk) DB::table('merchant_sweep_receipts')->insert($chunk);
            return $credits->contains(fn ($c) => (int) $c->id === $creditId) ? 'done' : 'retry';
        }, 3);
    }
}
