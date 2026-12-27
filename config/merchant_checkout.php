<?php

return [
    'enabled' => env('MERCHANT_CHECKOUT_ENABLED', false),
    // Canonical HTTPS origin, never the incoming Host header.
    'base_url' => env('MERCHANT_CHECKOUT_BASE_URL'),
    // Public access lifetime only; deposit expiry and receipt processing are unaffected.
    'access_minutes' => 20160,
    // Operator-approved per-merchant return destinations, e.g. {"1":"https://shop.example/orders"}
    'return_urls' => json_decode((string)env('MERCHANT_CHECKOUT_RETURN_URLS','{}'),true),
];
