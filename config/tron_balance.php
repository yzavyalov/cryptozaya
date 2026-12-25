<?php

return [
    // Use the application's configured cache by default. In production, set
    // TRON_BALANCE_CACHE_STORE=redis only after checking Redis connectivity.
    'cache_store' => env('TRON_BALANCE_CACHE_STORE'),
];
