<?php

namespace App\Services\Operations\Sweep;

use App\Services\Operations\OutgoingPreflight;

/** Read-only provider boundary; independent from all signing APIs. */
class MerchantSweepQuoteProvider
{
    public function quote(string $network, string $asset, string $from, string $to, string $amount): array
    {
        return app(OutgoingPreflight::class)->quote($network, $asset, $from, $to, $amount);
    }
}
