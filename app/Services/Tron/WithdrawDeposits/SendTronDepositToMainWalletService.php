<?php

namespace App\Services\Tron\WithdrawDeposits;

use App\Services\EncodeService;
use App\Services\Operations\MerchantWallet\MerchantWalletService;
use App\Services\Tron\TronService;

class SendTronDepositToMainWalletService
{
    public function __construct(TronService $tronService)
    {
        $this->tronService = $tronService;
    }
    public function send(array $balance, string $merchantMainWallet, string $depositWallet): void
    {
        throw new \RuntimeException('Legacy deposit collection disabled.');
    }
}
