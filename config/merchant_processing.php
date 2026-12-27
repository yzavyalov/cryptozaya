<?php

return [
    // Explicit opt-in; installation alone changes no payment behavior.
    'enabled' => env('MERCHANT_PROCESSING_ENABLED', false),
    'credit_deposits' => env('MERCHANT_DEPOSIT_CREDIT_ENABLED', false),
    'deposit_expiry_minutes' => (int) env('MERCHANT_DEPOSIT_EXPIRY_MINUTES', 0),
    'discovery_limit' => (int) env('MERCHANT_PROCESSING_DISCOVERY_LIMIT', 200),
    'dispatch_limit' => (int) env('MERCHANT_PROCESSING_DISPATCH_LIMIT', 300),
];
