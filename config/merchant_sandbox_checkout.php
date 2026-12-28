<?php

return [
    'enabled' => env('MERCHANT_SANDBOX_CHECKOUT_ENABLED', false),
    // Explicit canonical base; HTTPS or local loopback HTTP for XAMPP.
    'base_url' => env('MERCHANT_SANDBOX_CHECKOUT_BASE_URL'),
    'access_minutes' => 20160,
];
