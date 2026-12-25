<?php

namespace App\Services\Operations;

use App\Services\Ethereum\EthereumService;
use App\Services\Tron\TronService;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class WalletBalanceSnapshot
{
    private const FRESH_SECONDS = 120;
    private const RETENTION_SECONDS = 604800;
    private const FAILURE_SECONDS = 60;
    private const LOCK_SECONDS = 120;

    public static function decimal(mixed $units, int $decimals): string
    {
        $units = OutgoingPreflight::integer($units);
        if (!in_array($decimals, [6, 18], true)) {
            throw new \InvalidArgumentException('Invalid decimals');
        }
        $padded = str_pad($units, $decimals + 1, '0', STR_PAD_LEFT);
        $fraction = rtrim(substr($padded, -$decimals), '0');
        return substr($padded, 0, -$decimals).($fraction === '' ? '' : '.'.$fraction);
    }

    /** Compatible display API. Stale balances remain null, never zero. */
    public function read(string $network, string $address): array
    {
        return array_map(
            static fn (array $item) => $item['status'] === 'fresh' ? $item['balance'] : null,
            $this->readDetailed($network, $address)
        );
    }

    /** Display only. Never use as authorization or evidence of spendable funds. */
    public function readDetailed(string $network, string $address): array
    {
        $assets = match ($network) {
            'ethereum' => ['ETH' => 18, 'USDT' => 6, 'USDC' => 6],
            'tron' => ['TRX' => 6, 'USDT' => 6],
            default => [],
        };
        $result = array_fill_keys(array_keys($assets), $this->unavailable());
        if (!$assets || RecipientAddress::canonical($network, $address) === null) {
            return $result;
        }
        foreach ($assets as $asset => $decimals) {
            if ($network === 'tron') {
                $result[$asset] = $this->readTron($asset, $address, $decimals);
                continue;
            }
            // Ethereum retains its prior live-read behavior.
            try {
                $service = app(EthereumService::class);
                $raw = $asset === 'ETH'
                    ? $service->getETHBalance($address)['balance_wei']
                    : $service->erc20Balance($asset, $address);
                $result[$asset] = [
                    'balance' => self::decimal($raw, $decimals),
                    'status' => 'fresh',
                    'observed_at' => now()->getTimestamp(),
                ];
            } catch (Throwable) { /* unavailable */ }
        }
        return $result;
    }

    private function unavailable(): array
    {
        return ['balance' => null, 'status' => 'unavailable', 'observed_at' => null];
    }

    private function cached(mixed $record, int $decimals): array
    {
        if (!is_array($record) || !is_int($record['observed_at'] ?? null)) {
            return $this->unavailable();
        }
        $age = now()->getTimestamp() - $record['observed_at'];
        if ($age < 0 || $age >= self::RETENTION_SECONDS) {
            return $this->unavailable();
        }
        try {
            return [
                'balance' => self::decimal($record['units'] ?? null, $decimals),
                'status' => $age < self::FRESH_SECONDS ? 'fresh' : 'stale',
                'observed_at' => $record['observed_at'],
            ];
        } catch (Throwable) {
            return $this->unavailable();
        }
    }

    private function readTron(string $asset, string $address, int $decimals): array
    {
        // TRON Base58 addresses are case-sensitive; never lowercase them.
        $key = 'tron:balance:v1:'.hash('sha256', $asset.':'.$address);
        $fallback = $this->unavailable();
        $lock = null;
        $acquired = false;
        try {
            $store = config('tron_balance.cache_store');
            $cache = Cache::store(is_string($store) && $store !== '' ? $store : null);
            $fallback = $this->cached($cache->get($key), $decimals);
            if ($fallback['status'] === 'fresh' || $cache->get($key.':failure')) {
                return $fallback;
            }
            $lock = $cache->lock($key.':lock', self::LOCK_SECONDS);
            $acquired = $lock->get();
            if (!$acquired) {
                // No waiting or duplicate RPC during another request's refresh.
                return $this->cached($cache->get($key), $decimals);
            }
            $fallback = $this->cached($cache->get($key), $decimals);
            if ($fallback['status'] === 'fresh' || $cache->get($key.':failure')) {
                return $fallback;
            }
            try {
                $units = OutgoingPreflight::integer(app(TronService::class)->exactBalance($asset, $address));
                $record = ['units' => $units, 'observed_at' => now()->getTimestamp()];
                $fresh = $this->cached($record, $decimals);
            } catch (Throwable) {
                // Keep last successful value with its original timestamp/expiration.
                $cache->put($key.':failure', true, self::FAILURE_SECONDS);
                return $this->cached($cache->get($key), $decimals);
            }
            if (!$cache->put($key, $record, self::RETENTION_SECONDS)) {
                // The live read is valid for this response but cannot be cached.
                return $fresh;
            }
            $cache->forget($key.':failure');
            return $fresh;
        } catch (Throwable) {
            // Cache misconfiguration/outage must not trigger unlimited direct RPC calls.
            // Recheck age if a previous cached value had already been read.
            if ($fallback['observed_at'] !== null) {
                $age = now()->getTimestamp() - $fallback['observed_at'];
                if ($age >= 0 && $age < self::RETENTION_SECONDS) {
                    $fallback['status'] = $age < self::FRESH_SECONDS ? 'fresh' : 'stale';
                    return $fallback;
                }
            }
            return $this->unavailable();
        } finally {
            if ($acquired && $lock !== null) {
                try { $lock->release(); } catch (Throwable) { /* expires automatically */ }
            }
        }
    }
}
