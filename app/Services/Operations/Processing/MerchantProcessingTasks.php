<?php

namespace App\Services\Operations\Processing;

use App\Jobs\Merchant\RunMerchantProcessingTask;
use App\Services\Operations\Funding\MerchantFundingPolicy;
use App\Services\Operations\Funding\MerchantFundingRequests;
use App\Services\Operations\Funding\MerchantFundingExecutor;
use App\Services\Operations\Payouts\MerchantPayoutPolicy;
use App\Services\Operations\Payouts\MerchantPayoutExecutor;
use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\Ledger\MerchantLedgerPolicy;
use App\Services\Operations\Fees\MerchantFeePolicy;
use App\Services\Operations\Fees\MerchantFeeExecutor;
use App\Services\Operations\Sweep\MerchantSweepExecutor;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class MerchantProcessingTasks
{
    public function __construct(private MerchantProcessingSources $sources)
    {
    }

    public function discover(int $limit): int
    {
        if (!config('merchant_processing.enabled') || $limit <= 0) {
            return 0;
        }
        $count = 0;
        $groups = [];
        if (MerchantFundingPolicy::enabled()) app(MerchantFundingRequests::class)->registerDue($limit);
        foreach (['tron', 'ethereum'] as $network) {
            $groups[] = [MerchantProcessingSources::VERIFY, $network];
            if (MerchantPayoutPolicy::recoveryEnabled()) $groups[]=[MerchantProcessingSources::PAYOUT,$network];
            if (MerchantFundingPolicy::enabled()) $groups[] = [MerchantProcessingSources::FUNDING,$network];
            if (MerchantBalancePolicy::refreshEnabled()) $groups[] = [MerchantProcessingSources::BALANCE_REFRESH,$network];
            if (MerchantLedgerPolicy::enabled()) foreach ([MerchantProcessingSources::LEDGER_CHECKPOINT,MerchantProcessingSources::LEDGER_INCOMING,MerchantProcessingSources::LEDGER_OUTGOING] as $kind) $groups[]=[$kind,$network];
            if (config('merchant_processing.credit_deposits')) {
                $groups[] = [MerchantProcessingSources::CREDIT, $network];
            }
            $groups[] = [MerchantProcessingSources::RECONCILE, $network];
            if (MerchantFeePolicy::enabled()) {
                $groups[] = [MerchantProcessingSources::FEE_MAIN,$network];
                $groups[] = [MerchantProcessingSources::FEE_SWEEP,$network];
                if (MerchantFeePolicy::planningEnabled()) $groups[] = [MerchantProcessingSources::FEE_PLAN,$network];
                if (MerchantFeeExecutor::enabled()) $groups[] = [MerchantProcessingSources::FEE_EXECUTE,$network];
            }
            if (MerchantProcessingSources::sweepEnabled()) {
                $groups[] = [MerchantProcessingSources::SWEEP_PLAN, $network];
                $groups[] = [MerchantProcessingSources::SWEEP_QUOTE, $network];
                if (MerchantSweepExecutor::enabled()) $groups[] = [MerchantProcessingSources::SWEEP_EXECUTE, $network];
            }
        }
        if (config('merchant_callbacks.enabled')) {
            $groups[] = [MerchantProcessingSources::CALLBACK, null];
        }
        foreach ($groups as [$kind, $network]) {
            foreach ($this->sources->undiscovered($kind, $network, $limit) as $row) {
                DB::table('merchant_processing_tasks')->upsert([[
                    'kind' => $kind, 'subject_id' => (string) $row->id,
                    'queue' => MerchantProcessingSources::queue($kind, $network),
                    'state' => 'ready', 'next_attempt_at' => now(),
                    'created_at' => now(), 'updated_at' => now(),
                ]], ['kind', 'subject_id'], ['subject_id']);
                ++$count;
            }
        }

        return $count;
    }

    private function due(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where(function (Builder $q) {
                $q->whereIn('state', ['ready', 'retry'])->where('next_attempt_at', '<=', now());
            })->orWhere(function (Builder $q) {
                $q->whereIn('state', ['queued', 'running'])->where('lease_until', '<=', now());
            });
        });
    }

    /** Database queue + journal lease commit atomically on the same connection. */
    public function dispatch(int $limit): int
    {
        if (!config('merchant_processing.enabled') || $limit <= 0) {
            return 0;
        }
        $config = config('queue.connections.merchant-processing');
        if (($config['driver'] ?? null) !== 'merchant-database'
            || ($config['connection'] ?? null) !== null
            || ($config['table'] ?? null) !== 'jobs'
            || ($config['after_commit'] ?? true) !== false
            || (int) ($config['retry_after'] ?? 0) <= 120
            || DB::transactionLevel() !== 0) {
            throw new RuntimeException('Merchant processing queue configuration is unsafe.');
        }

        // Snapshot only eligible work. Empty/disabled queues consume no budget.
        // Each queue contributes at most $limit candidates, so the snapshot
        // remains bounded (the scheduled command caps $limit at 1000).
        $buckets = [];
        foreach (MerchantProcessingSources::queues() as $queue) {
            if ($queue === 'merchant-webhooks' && !config('merchant_callbacks.enabled')) {
                continue;
            }
            if (str_starts_with($queue, 'merchant-credit-') && !config('merchant_processing.credit_deposits')) {
                continue;
            }
            $rows = $this->due(DB::table('merchant_processing_tasks')->where('queue', $queue))
                ->selectRaw("id, CASE WHEN state IN ('ready', 'retry') THEN next_attempt_at ELSE lease_until END AS due_at")
                ->orderBy('due_at')->orderBy('id')->limit($limit)->get()->all();
            if ($rows !== []) {
                $buckets[] = ['queue' => $queue, 'rows' => $rows];
            }
        }

        // Start with the oldest eligible head, including when the budget is
        // smaller than the number of active queues. Round-robin thereafter:
        // every nonempty queue gets one opportunity before any gets another.
        usort($buckets, static function (array $a, array $b): int {
            $firstA = $a['rows'][0];
            $firstB = $b['rows'][0];
            return ((string) $firstA->due_at <=> (string) $firstB->due_at)
                ?: ((int) $firstA->id <=> (int) $firstB->id);
        });

        $count = 0;
        // No requery loop: a competing dispatcher may have claimed a candidate
        // after the snapshot. Skip it safely and continue with other candidates.
        for ($round = 0; $buckets !== [] && $count < $limit; ++$round) {
            foreach ($buckets as $index => $bucket) {
                $queue = $bucket['queue'];
                $id = (int) $bucket['rows'][$round]->id;
                if (!isset($bucket['rows'][$round + 1])) {
                    unset($buckets[$index]);
                }
                $queued = DB::transaction(function () use ($id, $queue) {
                    $row = $this->due(DB::table('merchant_processing_tasks')->where('id', $id)->where('queue', $queue))
                        ->lockForUpdate()->first();
                    if (!$row) {
                        return false;
                    }
                    $token = (string) Str::uuid();
                    DB::table('merchant_processing_tasks')->where('id', $id)->update([
                        'state' => 'queued', 'lease_token' => $token,
                        'lease_until' => now()->addMinutes(15), 'next_attempt_at' => null,
                        'updated_at' => now(),
                    ]);
                    Queue::connection('merchant-processing')->pushOn($queue, new RunMerchantProcessingTask((int) $id, $token));
                    return true;
                }, 3);
                if ($queued) {
                    ++$count;
                    if ($count === $limit) {
                        break;
                    }
                }
            }
        }

        return $count;
    }

    public function run(int $id, string $token): void
    {
        if (!config('merchant_processing.enabled')) {
            return;
        }
        $row = DB::transaction(function () use ($id, $token) {
            $row = DB::table('merchant_processing_tasks')->where('id', $id)
                ->where('state', 'queued')->where('lease_token', $token)
                ->where('lease_until', '>', now())->lockForUpdate()->first();
            if (!$row) {
                return null;
            }
            DB::table('merchant_processing_tasks')->where('id', $id)->update([
                'state' => 'running', 'attempts' => DB::raw('attempts + 1'),
                'lease_until' => now()->addMinutes(4), 'updated_at' => now(),
            ]);
            return $row;
        });
        if (!$row) {
            return; // Old or duplicate transport job; it no longer owns the task.
        }
        $result = 'retry';
        $reason = 'not_ready';
        try {
            $result = $this->sources->execute($row->kind, $row->subject_id);
            $reason = match ($result) {
                'done' => 'completed',
                'review' => 'source_requires_review',
                default => 'not_ready',
            };
        } catch (Throwable) {
            // Do not store provider response bodies, credentials or exception messages.
            $result = 'retry';
            $reason = 'processing_error';
        }

        $delay = min(900, 15 * (2 ** min(6, (int) $row->attempts)));
        // A signed TRON payload expires quickly. Use a short delay for progress,
        // but back off reconciliation against a potentially unavailable provider.
        if ($row->kind === MerchantProcessingSources::SWEEP_EXECUTE) {
            $state = DB::table('merchant_sweep_batches')->where('id',$row->subject_id)->value('state');
            $purpose = $state==='funding'?'funding':'sweep';
            $phase = DB::table('merchant_sweep_transfers as t')->join('outgoing_transfer_attempts as o','o.id','=','t.id')
                ->where('t.sweep_batch_id',$row->subject_id)->where('t.purpose',$purpose)->value('o.status');
            if ($phase===MerchantSweepExecutor::SIGNED) $delay=5;
            elseif (in_array($phase,[MerchantSweepExecutor::UNKNOWN,MerchantSweepExecutor::SUBMITTED],true)) $delay=30;
            else $delay=15;
        }
        if ($row->kind===MerchantProcessingSources::FEE_EXECUTE) {
            $phase=DB::table('merchant_fee_transfers as t')->join('outgoing_transfer_attempts as o','o.id','=','t.id')
                ->where('t.fee_batch_id',$row->subject_id)->value('o.status');
            if ($phase===MerchantFeeExecutor::SIGNED) $delay=5;
            elseif (in_array($phase,[MerchantFeeExecutor::UNKNOWN,MerchantFeeExecutor::SUBMITTED],true)) $delay=30;
            elseif ($phase===MerchantFeeExecutor::SIGNING) $delay=15;
        }
        if ($row->kind===MerchantProcessingSources::PAYOUT) {
            $phase=DB::table('outgoing_transfer_attempts')->where('id',$row->subject_id)->where('source',MerchantPayoutExecutor::SOURCE)->value('status');
            if ($phase===MerchantPayoutExecutor::SIGNED) $delay=5;
            elseif (in_array($phase,[MerchantPayoutExecutor::UNKNOWN,MerchantPayoutExecutor::SUBMITTED],true)) $delay=30;
            elseif ($phase===MerchantPayoutExecutor::SIGNING) $delay=15;
        }
        if ($row->kind===MerchantProcessingSources::FUNDING) {
            $phase=DB::table('merchant_funding_transfers as t')->join('outgoing_transfer_attempts as o','o.id','=','t.id')
                ->where('t.funding_request_id',$row->subject_id)->value('o.status');
            if ($phase===MerchantFundingExecutor::SIGNED) $delay=5;
            elseif (in_array($phase,[MerchantFundingExecutor::UNKNOWN,MerchantFundingExecutor::SUBMITTED],true)) $delay=30;
            elseif ($phase===MerchantFundingExecutor::SIGNING) $delay=15;
        }
        DB::table('merchant_processing_tasks')->where('id', $id)->where('state', 'running')
            ->where('lease_token', $token)->update([
                'state' => $result, 'last_result' => $reason,
                'next_attempt_at' => $result === 'retry' ? now()->addSeconds($delay) : null,
                'lease_until' => null, 'lease_token' => null, 'updated_at' => now(),
            ]);
    }
}
