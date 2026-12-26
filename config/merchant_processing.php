<?php

return [
    // Explicit opt-in; installation alone changes no payment behavior.
    'enabled' => env('MERCHANT_PROCESSING_ENABLED', false),
    'discovery_limit' => (int) env('MERCHANT_PROCESSING_DISCOVERY_LIMIT', 200),
    'dispatch_limit' => (int) env('MERCHANT_PROCESSING_DISPATCH_LIMIT', 300),
];
