<?php

namespace App\Services\Tron\WithdrawDeposits;

use App\DTO\Withdraw\WithdrawPlanDto;
use App\Http\Enums\MerchantTransactionStatusEnum;
use App\Services\Tron\TronWalletBalanceService;
use Throwable;

class WithdrawFromDepositsTronService
{
    public function __construct(
        protected CalculationCommissionService $commissionService,
        protected TronWalletBalanceService $tronWalletBalanceService,
        protected SendTronDepositToMainWalletService $sendTronDepositToMainWalletService,
        protected TransferTRXfromMainWalletToDepositWalletService $transferTRXfromMainWalletToDepositWalletService,
        protected CheckAnotherDepositsForWalletService $checkAnotherDepositsForWalletService,
    ) {
    }

    public function depositsPlan($deposits, $merchantMainWallet): WithdrawPlanDto
    {
        return WithdrawPlanDto::error('Deposit collection is temporarily disabled pending durable workflow.');
    }
}
