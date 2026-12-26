<?php

namespace App\Jobs\Merchant;

use App\Services\Operations\Processing\MerchantProcessingTasks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

final class RunMerchantProcessingTask implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 120;

    public function __construct(public readonly int $taskId, public readonly string $leaseToken)
    {
    }

    public function handle(MerchantProcessingTasks $tasks): void
    {
        $tasks->run($this->taskId, $this->leaseToken);
    }
}
