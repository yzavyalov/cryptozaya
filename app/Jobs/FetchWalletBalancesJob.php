<?php

namespace App\Jobs;

use App\Services\Operations\BalanceService;
use App\Services\Tron\TronService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class FetchWalletBalancesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $wallet;

    /**
     * Create a new job instance.
     */
    public function __construct(array $wallet)
    {
        $this->wallet = $wallet;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        // Old queued jobs are intentionally inert; no legacy balance write or network request.
    }
}
