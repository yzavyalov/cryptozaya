<?php
namespace App\Services\Tron;
use App\Models\Wallet;
class TronDepositMonitorService
{
    public function scanWallet(Wallet $wallet)
    {
        throw new \LogicException('Legacy scanner disabled; use verified incoming pipeline.');
    }
}
