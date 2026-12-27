<?php

return [
    // Explicit mainnet-only opt-in, independent from processing and broadcasting.
    'enabled' => env('MERCHANT_PAYMENT_LINKS_ENABLED', false),
];
