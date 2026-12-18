<?php
namespace App\Services\Operations;

use App\Services\Ethereum\EthereumService;
use App\Services\Tron\TronService;

final class WalletBalanceSnapshot
{
    public static function decimal(mixed $units, int $decimals): string
    {
        $units = OutgoingPreflight::integer($units);
        if (!in_array($decimals, [6,18], true)) throw new \InvalidArgumentException('Invalid decimals');
        $padded = str_pad($units, $decimals + 1, '0', STR_PAD_LEFT);
        $fraction = rtrim(substr($padded, -$decimals), '0');
        return substr($padded, 0, -$decimals).($fraction === '' ? '' : '.'.$fraction);
    }

    /** Null means unavailable, never zero. Each asset is independent. */
    public function read(string $network, string $address): array
    {
        $assets = match ($network) {
            'ethereum' => ['ETH'=>18,'USDT'=>6,'USDC'=>6],
            'tron' => ['TRX'=>6,'USDT'=>6],
            default => [],
        };
        $result = array_fill_keys(array_keys($assets), null);
        if (RecipientAddress::canonical($network, $address) === null) return $result;
        foreach ($assets as $asset => $decimals) {
            try {
                $raw = $network === 'ethereum'
                    ? ($asset === 'ETH' ? app(EthereumService::class)->getETHBalance($address)['balance_wei'] : app(EthereumService::class)->erc20Balance($asset, $address))
                    : app(TronService::class)->exactBalance($asset, $address);
                $result[$asset] = self::decimal($raw, $decimals);
            } catch (\Throwable) { /* unavailable */ }
        }
        return $result;
    }
}
