<?php

namespace App\Services\Operations\Balances;

use App\Services\Ethereum\EthereumService;
use App\Services\Tron\TronService;
use App\Services\Operations\OutgoingPreflight;

/** One uncached, exact balance call. These are observations, not finalized ledger positions. */
class MerchantBalanceProvider
{
    public function read(string $network,string $asset,string $address): string
    {
        if (!isset(MerchantBalancePolicy::assets($network)[$asset])) throw new \InvalidArgumentException('Unsupported asset.');
        $raw=match($network) {
            'tron'=>app(TronService::class)->exactBalance($asset,$address),
            'ethereum'=>$asset==='ETH'?(app(EthereumService::class)->getETHBalance($address)['balance_wei']??null):
                app(EthereumService::class)->erc20Balance($asset,$address),
        };
        return OutgoingPreflight::integer($raw);
    }
}
