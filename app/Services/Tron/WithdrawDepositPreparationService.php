<?php

namespace App\Services\Tron;

use App\DTO\Withdraw\WithdrawPlanDto;
use App\Http\Enums\MerchantTransactionStatusEnum;
use App\Http\Enums\MerchantTypeTransactionEnum;
use App\Models\MerchantWallet;
use App\Services\Tron\WithdrawDeposits\WithdrawFromDepositsTronService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Throwable;

class WithdrawDepositPreparationService
{
    public function __construct(
        private readonly TronService $tronService,
        private readonly WithdrawFromDepositsTronService $withdrawFromDepositsTronService,
    ) {
    }

    public function buildWithdrawPlan(int $walletId): WithdrawPlanDto
    {
        return WithdrawPlanDto::error('Legacy collection disabled.');
    }
}
