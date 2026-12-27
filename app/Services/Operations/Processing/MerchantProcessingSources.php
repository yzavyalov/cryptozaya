<?php

namespace App\Services\Operations\Processing;

use App\Services\Operations\IncomingVerificationService;
use App\Services\Operations\Funding\MerchantFundingPolicy;
use App\Services\Operations\Funding\MerchantFundingExecutor;
use App\Services\Operations\Payouts\MerchantPayoutPolicy;
use App\Services\Operations\Payouts\MerchantPayoutExecutor;
use App\Services\Operations\Ledger\MerchantLedgerPolicy;
use App\Services\Operations\Ledger\MerchantLedgerCheckpoints;
use App\Services\Operations\Ledger\MerchantLedgerMovements;
use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\Balances\MerchantBalanceRefresh;
use App\Services\Operations\Fees\MerchantFeePolicy;
use App\Services\Operations\Fees\MerchantFeeLedger;
use App\Services\Operations\Fees\MerchantFeePlanner;
use App\Services\Operations\Fees\MerchantFeeExecutor;
use App\Services\Operations\MerchantCallbackOutbox;
use App\Services\Operations\MerchantDepositProcessor;
use App\Services\Operations\OutgoingReconciliationService;
use App\Services\Operations\Sweep\MerchantSweepPlanner;
use App\Services\Operations\Sweep\MerchantSweepExecutor;
use App\Services\Operations\Sweep\MerchantSweepQuoter;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Durable source routing, including explicitly gated sweep execution. */
final class MerchantProcessingSources
{
    public const VERIFY = 'verify_incoming';
    public const CREDIT = 'credit_deposit';
    public const RECONCILE = 'reconcile_outgoing';
    public const CALLBACK = 'deliver_callback';
    public const SWEEP_PLAN = 'plan_sweep';
    public const SWEEP_QUOTE = 'quote_sweep';
    public const SWEEP_EXECUTE = 'execute_sweep';
    public const FEE_MAIN = 'fee_main_event';
    public const FEE_SWEEP = 'fee_sweep_batch';
    public const FEE_PLAN = 'fee_plan';
    public const FEE_EXECUTE = 'fee_execute';
    public const FUNDING = 'payout_funding';
    public const PAYOUT = 'execute_payout';
    public const BALANCE_REFRESH = 'balance_refresh';
    public const LEDGER_CHECKPOINT = 'ledger_checkpoint';
    public const LEDGER_INCOMING = 'ledger_incoming';
    public const LEDGER_OUTGOING = 'ledger_outgoing';

    public static function sweepEnabled(): bool
    {
        return (bool) config('merchant_processing.sweep_planning') && MerchantSweepPlanner::floor() !== null;
    }

    public static function queues(): array
    {
        $queues = [
            'merchant-verify-tron', 'merchant-verify-ethereum',
            'merchant-reconcile-tron', 'merchant-reconcile-ethereum',
            'merchant-webhooks',
        ];
        if (config('merchant_processing.credit_deposits')) {
            $queues[] = 'merchant-credit-tron';
            $queues[] = 'merchant-credit-ethereum';
        }
        if (self::sweepEnabled()) {
            foreach (['tron', 'ethereum'] as $network) {
                $queues[] = self::queue(self::SWEEP_PLAN, $network);
                $queues[] = self::queue(self::SWEEP_QUOTE, $network);
                if (MerchantSweepExecutor::enabled()) $queues[] = self::queue(self::SWEEP_EXECUTE, $network);
            }
        }
        foreach (['tron','ethereum'] as $network) {
            if (MerchantPayoutPolicy::recoveryEnabled()) $queues[]=self::queue(self::PAYOUT,$network);
            if (MerchantFundingPolicy::enabled()) $queues[] = self::queue(self::FUNDING,$network);
            if (MerchantBalancePolicy::refreshEnabled()) $queues[] = self::queue(self::BALANCE_REFRESH,$network);
            if (MerchantLedgerPolicy::enabled()) foreach ([self::LEDGER_CHECKPOINT,self::LEDGER_INCOMING,self::LEDGER_OUTGOING] as $kind) $queues[]=self::queue($kind,$network);
            if (MerchantFeePolicy::enabled()) {
                $queues[] = self::queue(self::FEE_MAIN,$network);
                $queues[] = self::queue(self::FEE_SWEEP,$network);
                if (MerchantFeePolicy::planningEnabled()) $queues[] = self::queue(self::FEE_PLAN,$network);
                if (MerchantFeeExecutor::enabled()) $queues[] = self::queue(self::FEE_EXECUTE,$network);
            }
        }
        return $queues;
    }

    public static function queue(string $kind, ?string $network = null): string
    {
        if ($kind === self::CALLBACK) {
            return 'merchant-webhooks';
        }
        if (!in_array($network, ['tron', 'ethereum'], true)) {
            throw new InvalidArgumentException('Unsupported processing network.');
        }

        return match ($kind) {
            self::VERIFY => 'merchant-verify-'.$network,
            self::CREDIT => 'merchant-credit-'.$network,
            self::RECONCILE => 'merchant-reconcile-'.$network,
            self::SWEEP_PLAN => 'merchant-sweep-plan-'.$network,
            self::SWEEP_QUOTE => 'merchant-sweep-quote-'.$network,
            self::SWEEP_EXECUTE => 'merchant-sweep-execute-'.$network,
            self::FEE_MAIN => 'merchant-fee-main-'.$network,
            self::FEE_SWEEP => 'merchant-fee-sweep-'.$network,
            self::FEE_PLAN => 'merchant-fee-plan-'.$network,
            self::FEE_EXECUTE => 'merchant-fee-execute-'.$network,
            self::FUNDING => 'merchant-funding-'.$network,
            self::PAYOUT => 'merchant-payout-'.$network,
            self::BALANCE_REFRESH => 'merchant-balance-'.$network,
            self::LEDGER_CHECKPOINT => 'merchant-ledger-checkpoint-'.$network,
            self::LEDGER_INCOMING => 'merchant-ledger-incoming-'.$network,
            self::LEDGER_OUTGOING => 'merchant-ledger-outgoing-'.$network,
            default => throw new InvalidArgumentException('Unknown processing kind.'),
        };
    }

    private function incoming(bool $credit = false, bool $main = false): Builder
    {
        return DB::table('incoming_transfer_events as s')
            ->whereIn('s.network', ['tron', 'ethereum'])
            ->where('s.status', ($credit || $main) ? 'verified' : 'observed')
            ->whereExists(function (Builder $q) use ($credit,$main) {
                $q->selectRaw('1')->from('merchant_wallets as w')
                    ->whereColumn('w.network', 's.network')
                    ->when($credit, fn (Builder $q) => $q->where('w.status', 1))
                    ->when($main, fn (Builder $q) => $q->where('w.status', 3))
                    ->where(function (Builder $match) {
                        $match->where(function (Builder $eth) {
                            $eth->where('s.network', 'ethereum')
                                ->whereRaw('LOWER(w.number) = LOWER(s.recipient)');
                        })->orWhere(function (Builder $tron) {
                            // MySQL's default collation is case-insensitive.
                            $tron->where('s.network', 'tron')
                                ->whereColumn('w.number', 's.recipient')
                                ->whereRaw('HEX(w.number) = HEX(s.recipient)');
                        });
                    });
            });
    }

    private function outgoing(): Builder
    {
        return DB::table('outgoing_transfer_attempts as s')
            ->where('s.source', 'merchant_api')->where('s.wallet_type', 'merchant_wallet')
            ->where('s.status', 'submitted')->whereNotNull('s.tx_hash')
            ->whereIn('s.network', ['tron', 'ethereum']);
    }

    private function callbacks(): Builder
    {
        return DB::table('merchant_callback_outbox as s')
            ->where(function (Builder $q) {
                $q->where(function (Builder $q) {
                    $q->whereIn('s.status', ['pending', 'retry'])
                        ->where('s.attempts', '<', 10)->where('s.next_attempt_at', '<=', now());
                })->orWhere(function (Builder $q) {
                    // Includes expired final attempts for transition to dead/review.
                    $q->where('s.status', 'sending')->where('s.lease_until', '<=', now());
                });
            });
    }

    private function sweepCredits(): Builder
    {
        return DB::table('incoming_transfer_credits as s')
            ->where('s.wallet_type', 'merchant')->whereNotNull('s.merchant_transaction_id')
            ->where('s.id', '>=', MerchantSweepPlanner::floor() ?? PHP_INT_MAX)
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('merchant_wallets as w')
                ->whereColumn('w.id', 's.wallet_id')->where('w.status', 1))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('merchant_sweep_receipts as r')
                ->whereColumn('r.incoming_transfer_credit_id', 's.id'));
    }

    private function sweepQuotes(): Builder
    {
        return DB::table('merchant_sweep_batches as s')
            ->whereIn('s.state', ['planned', 'quote_retry', 'waiting_main_funds']);
    }

    /** Source rows are durable even if discovery or queue insertion fails. */
    public function undiscovered(string $kind, ?string $network, int $limit): iterable
    {
        if (in_array($kind, [self::SWEEP_PLAN, self::SWEEP_QUOTE], true) && !self::sweepEnabled()) return [];
        if ($kind===self::SWEEP_EXECUTE && !MerchantSweepExecutor::enabled()) return [];
        if (in_array($kind,[self::FEE_MAIN,self::FEE_SWEEP],true) && !MerchantFeePolicy::enabled()) return [];
        if ($kind===self::FEE_PLAN && !MerchantFeePolicy::planningEnabled()) return [];
        if ($kind===self::FEE_EXECUTE && !MerchantFeeExecutor::enabled()) return [];
        if ($kind===self::PAYOUT && !MerchantPayoutPolicy::recoveryEnabled()) return [];
        if ($kind===self::FUNDING && !MerchantFundingPolicy::enabled()) return [];
        if ($kind===self::BALANCE_REFRESH && !MerchantBalancePolicy::refreshEnabled()) return [];
        if (in_array($kind,[self::LEDGER_CHECKPOINT,self::LEDGER_INCOMING,self::LEDGER_OUTGOING],true) && !MerchantLedgerPolicy::enabled()) return [];
        $cast = DB::connection()->getDriverName() === 'sqlite' ? 'TEXT' : 'CHAR';
        $query = match ($kind) {
            self::VERIFY => $this->incoming(),
            self::CREDIT => $this->incoming(true),
            self::RECONCILE => $this->outgoing(),
            self::CALLBACK => $this->callbacks(),
            self::SWEEP_PLAN => $this->sweepCredits(),
            self::SWEEP_QUOTE => $this->sweepQuotes(),
            self::SWEEP_EXECUTE => DB::table('merchant_sweep_batches as s')
                ->whereIn('s.state',['ready_for_funding','ready_for_sweep','funding','funded','sweeping']),
            self::FEE_MAIN => $this->incoming(false,true)->where('s.id','>=',MerchantFeePolicy::eventFloor())
                ->whereNotExists(fn (Builder $q)=>$q->selectRaw('1')->from('merchant_fee_entries as f')
                    ->where('f.source_type','main_event')->whereRaw("f.source_id = CAST(s.id AS $cast)")),
            self::FEE_SWEEP => DB::table('merchant_sweep_batches as s')->where('s.state','collected')
                ->whereExists(fn (Builder $q)=>$q->selectRaw('1')->from('merchant_sweep_receipts as r')
                    ->whereColumn('r.sweep_batch_id','s.id')->where('r.incoming_transfer_credit_id','>=',MerchantFeePolicy::creditFloor()))
                ->whereNotExists(fn (Builder $q)=>$q->selectRaw('1')->from('merchant_fee_entries as f')
                    ->where('f.source_type','sweep_batch')->whereColumn('f.source_id','s.id')),
            self::PAYOUT => DB::table('merchant_payout_requests as s')
                ->whereIn('s.state',MerchantPayoutPolicy::executionEnabled()?['queued','paying']:['paying']),
            self::FUNDING => DB::table('merchant_funding_requests as s')->whereIn('s.state',['checking','planned','paying']),
            self::BALANCE_REFRESH => DB::table('merchant_balance_refreshes as s')->where('s.state','pending'),
            self::LEDGER_CHECKPOINT => DB::table('merchant_ledger_checkpoints as s')->where('s.state','pending'),
            self::LEDGER_INCOMING => DB::table('incoming_transfer_events as s')->whereIn('s.status',['verified','credited'])
                ->whereExists(fn(Builder $q)=>$q->selectRaw('1')->from('merchant_ledger_openings as l')
                    ->whereColumn('l.network','s.network')->whereColumn('l.block_number','<','s.block_number')
                    ->whereRaw($network==='ethereum'?'LOWER(l.address) = LOWER(s.recipient)':'HEX(l.address) = HEX(s.recipient)')),
            self::LEDGER_OUTGOING => DB::table('outgoing_transfer_attempts as s')->where('s.wallet_type','merchant_wallet')
                ->whereIn('s.status',['confirmed','failed'])->whereNull('s.active_sender')->whereNotNull('s.tx_hash')
                ->whereIn('s.source',['manual','merchant_api','merchant_fee','merchant_sweep','merchant_payout','merchant_funding'])
                ->whereExists(fn(Builder $q)=>$q->selectRaw('1')->from('merchant_ledger_openings as l')->whereColumn('l.wallet_id','s.wallet_id'))
                ->whereNotExists(fn(Builder $q)=>$q->selectRaw('1')->from('merchant_ledger_outgoing_proofs as p')->whereColumn('p.id','s.id')),
            self::FEE_EXECUTE => DB::table('merchant_fee_batches as s')->whereIn('s.state',['planned','paying']),
            self::FEE_PLAN => DB::table('merchant_fee_entries as s')->where('s.state','pending')->whereNull('s.fee_batch_id')
                ->whereExists(fn (Builder $q)=>$q->selectRaw('1')->from('merchant_fee_accounts as a')
                    ->whereColumn('a.id','s.fee_account_id')->where('a.network',$network)),
            default => throw new InvalidArgumentException('Unknown processing kind.'),
        };
        if (!in_array($kind,[self::CALLBACK,self::FEE_PLAN],true)) {
            $query->where('s.network', $network);
        }
        $query->whereNotExists(function (Builder $q) use ($kind, $cast) {
            $q->selectRaw('1')->from('merchant_processing_tasks as t')
                ->where('t.kind', $kind)->whereRaw("t.subject_id = CAST(s.id AS $cast)");
        });

        return $query->orderBy('s.created_at')->orderBy('s.id')->limit($limit)->get(['s.id']);
    }

    /** Executes only the registered task type, with its independent opt-in. */
    public function execute(string $kind, string $subjectId): string
    {
        if ($kind===self::PAYOUT) return app(MerchantPayoutExecutor::class)->process($subjectId);
        if ($kind===self::FUNDING) return app(MerchantFundingExecutor::class)->process($subjectId);
        if ($kind===self::BALANCE_REFRESH) return app(MerchantBalanceRefresh::class)->process($subjectId);
        if ($kind===self::LEDGER_CHECKPOINT) return app(MerchantLedgerCheckpoints::class)->process($subjectId);
        if ($kind===self::LEDGER_INCOMING) return app(MerchantLedgerMovements::class)->incoming((int)$subjectId);
        if ($kind===self::LEDGER_OUTGOING) return app(MerchantLedgerMovements::class)->outgoing($subjectId);
        if ($kind===self::FEE_MAIN) return app(MerchantFeeLedger::class)->accrueMain((int)$subjectId);
        if ($kind===self::FEE_SWEEP) return app(MerchantFeeLedger::class)->accrueSweep($subjectId);
        if ($kind===self::FEE_PLAN) return app(MerchantFeePlanner::class)->plan((int)$subjectId);
        if ($kind===self::FEE_EXECUTE) return app(MerchantFeeExecutor::class)->process($subjectId);
        if ($kind === self::SWEEP_EXECUTE) {
            return MerchantSweepExecutor::enabled() ? app(MerchantSweepExecutor::class)->process($subjectId) : 'retry';
        }
        if (in_array($kind, [self::SWEEP_PLAN, self::SWEEP_QUOTE], true)) {
            if (!self::sweepEnabled()) return 'retry';
            return $kind === self::SWEEP_PLAN
                ? app(MerchantSweepPlanner::class)->plan((int) $subjectId)
                : app(MerchantSweepQuoter::class)->quote($subjectId);
        }
        if ($kind === self::VERIFY) {
            $row = $this->incoming()->where('s.id', $subjectId)->first();
            if (!$row) {
                return $this->sourceGone('incoming_transfer_events', $subjectId, ['verified', 'credited']);
            }
            return app(IncomingVerificationService::class)->verify($row) ? 'done' : 'retry';
        }
        if ($kind === self::CREDIT) {
            if (!config('merchant_processing.credit_deposits')) return 'retry';
            return match (app(MerchantDepositProcessor::class)->process((int) $subjectId)) {
                'credited', 'already_credited' => 'done',
                'review' => 'review',
                default => 'retry',
            };
        }
        if ($kind === self::RECONCILE) {
            $row = $this->outgoing()->where('s.id', $subjectId)->first();
            if (!$row) {
                return $this->sourceGone('outgoing_transfer_attempts', $subjectId, ['confirmed', 'failed']);
            }
            return app(OutgoingReconciliationService::class)->reconcile($row) ? 'done' : 'retry';
        }
        if ($kind === self::CALLBACK) {
            if (!config('merchant_callbacks.enabled')) {
                return 'retry';
            }
            // Recover an expired last attempt without sending an eleventh.
            DB::table('merchant_callback_outbox')->where('id', $subjectId)
                ->where('status', 'sending')->where('attempts', '>=', 10)->where('lease_until', '<=', now())
                ->update(['status' => 'dead', 'lease_until' => null, 'lease_token' => null, 'updated_at' => now()]);
            $row = $this->callbacks()->where('s.id', $subjectId)->first();
            if ($row) {
                app(MerchantCallbackOutbox::class)->deliver($subjectId);
            }
            $status = DB::table('merchant_callback_outbox')->where('id', $subjectId)->value('status');
            return match ($status) {
                'delivered' => 'done',
                'dead', null => 'review',
                default => 'retry',
            };
        }

        throw new InvalidArgumentException('Unknown processing kind.');
    }

    private function sourceGone(string $table, string $id, array $terminal): string
    {
        $status = DB::table($table)->where('id', $id)->value('status');
        return in_array($status, $terminal, true) ? 'done' : 'review';
    }
}
