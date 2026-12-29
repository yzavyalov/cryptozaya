<?php

namespace App\Services\Operations\Ledger;

/** Roll back ledger legs and proof if the corresponding payout hold cannot settle. */
final class MerchantLedgerSettlementReview extends \RuntimeException {}
