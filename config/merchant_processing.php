<?php

return [
    // Explicit opt-in; new merchant API payouts fail closed until enabled.
    'enabled' => env('MERCHANT_PROCESSING_ENABLED', false),
    'credit_deposits' => env('MERCHANT_DEPOSIT_CREDIT_ENABLED', false),
    // Separate opt-ins; floor must be explicitly reviewed.
    'sweep_planning' => env('MERCHANT_SWEEP_PLANNING_ENABLED', false),
    'sweep_first_credit_id' => env('MERCHANT_SWEEP_FIRST_CREDIT_ID'),
    'sweep_execution' => env('MERCHANT_SWEEP_EXECUTION_ENABLED', false),
    'sweep_broadcast' => env('MERCHANT_SWEEP_BROADCAST_ENABLED', false),
    // Fee accounting, planning and execution are independently gated.
    'fee_accrual' => env('MERCHANT_FEE_ACCRUAL_ENABLED', false),
    'fee_planning' => env('MERCHANT_FEE_PLANNING_ENABLED', false),
    'fee_execution' => env('MERCHANT_FEE_EXECUTION_ENABLED', false),
    'fee_broadcast' => env('MERCHANT_FEE_BROADCAST_ENABLED', false),
    'fee_first_event_id' => env('MERCHANT_FEE_FIRST_EVENT_ID'),
    'fee_first_credit_id' => env('MERCHANT_FEE_FIRST_CREDIT_ID'),
    'fee_wallets' => [
        'tron' => env('MERCHANT_FEE_TRON_WALLET'),
        'ethereum' => env('MERCHANT_FEE_ETHEREUM_WALLET'),
    ],
    'fee_batch_min_entries' => (int) env('MERCHANT_FEE_BATCH_MIN_ENTRIES', 10),
    'fee_batch_max_wait_minutes' => (int) env('MERCHANT_FEE_BATCH_MAX_WAIT_MINUTES', 15),
    // Observational snapshots and internal holds.
    'balance_refresh' => env('MERCHANT_BALANCE_REFRESH_ENABLED', false),
    'payout_reservations' => env('MERCHANT_PAYOUT_RESERVATIONS_ENABLED', false),
    // 06B: queued API payout intake, execution and broadcast.
    'payout_intake' => env('MERCHANT_PAYOUT_INTAKE_ENABLED', false),
    'payout_execution' => env('MERCHANT_PAYOUT_EXECUTION_ENABLED', false),
    'payout_broadcast' => env('MERCHANT_PAYOUT_BROADCAST_ENABLED', false),
    'funding_planning' => env('MERCHANT_FUNDING_PLANNING_ENABLED', false),
    'funding_execution' => env('MERCHANT_FUNDING_EXECUTION_ENABLED', false),
    'funding_broadcast' => env('MERCHANT_FUNDING_BROADCAST_ENABLED', false),
    'financial_ledger' => env('MERCHANT_FINANCIAL_LEDGER_ENABLED', false),
    'balance_snapshot_seconds' => (int) env('MERCHANT_BALANCE_SNAPSHOT_SECONDS', 120),
    'deposit_expiry_minutes' => (int) env('MERCHANT_DEPOSIT_EXPIRY_MINUTES', 0),
    'discovery_limit' => (int) env('MERCHANT_PROCESSING_DISCOVERY_LIMIT', 200),
    'dispatch_limit' => (int) env('MERCHANT_PROCESSING_DISPATCH_LIMIT', 300),
];
