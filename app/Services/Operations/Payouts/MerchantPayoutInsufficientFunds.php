<?php
namespace App\Services\Operations\Payouts;

/** Only an exact, validated balance/fee comparison may produce this exception. */
final class MerchantPayoutInsufficientFunds extends \RuntimeException {}
