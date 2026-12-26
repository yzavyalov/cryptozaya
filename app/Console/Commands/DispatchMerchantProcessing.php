<?php

namespace App\Console\Commands;

use App\Services\Operations\Processing\MerchantProcessingTasks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class DispatchMerchantProcessing extends Command
{
    protected $signature = 'merchant:processing {--apply : Discover and enqueue eligible merchant work}';
    protected $description = 'Inspect merchant processing queues; enqueue only with explicit enablement';

    public function handle(MerchantProcessingTasks $tasks): int
    {
        if ($this->option('apply')) {
            if (!config('merchant_processing.enabled')) {
                $this->error('Merchant processing disabled.');
                return self::FAILURE;
            }
            $discoverLimit = max(1, min(1000, (int) config('merchant_processing.discovery_limit')));
            $dispatchLimit = max(5, min(1000, (int) config('merchant_processing.dispatch_limit')));
            $this->info('Discovered: '.$tasks->discover($discoverLimit));
            $this->info('Enqueued: '.$tasks->dispatch($dispatchLimit));
        }
        $rows = DB::table('merchant_processing_tasks')
            ->selectRaw('queue, state, COUNT(*) AS total, MAX(attempts) AS max_attempts, MIN(created_at) AS oldest')
            ->groupBy('queue', 'state')->orderBy('queue')->orderBy('state')->get();
        $this->table(['Queue', 'State', 'Count', 'Max attempts', 'Oldest'], $rows->map(fn ($r) => [
            $r->queue, $r->state, $r->total, $r->max_attempts, $r->oldest,
        ])->all());

        return self::SUCCESS;
    }
}
