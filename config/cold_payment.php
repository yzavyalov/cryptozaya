<?php
return [
    'enabled' => env('COLD_PAYMENT_ENABLED', false),
    // Keep false pending broadcast and reconciliation integration tests.
    'broadcast_enabled' => env('COLD_PAYMENT_BROADCAST_ENABLED', false),
    'ticket_ttl' => 90,
];
