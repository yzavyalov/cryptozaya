<?php

namespace App\Services\Operations\Processing;

use App\Services\Operations\IncomingVerificationService;
use App\Services\Operations\MerchantCallbackOutbox;
use App\Services\Operations\MerchantDepositProcessor;
use App\Services\Operations\OutgoingReconciliationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Verify, credit, reconcile and deliver; never sign or broadcast. */
final class MerchantProcessingSources
{
    public const VERIFY = 'verify_incoming';
    public const CREDIT = 'credit_deposit';
    public const RECONCILE = 'reconcile_outgoing';
    public const CALLBACK = 'deliver_callback';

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
            default => throw new InvalidArgumentException('Unknown processing kind.'),
        };
    }

    private function incoming(bool $credit = false): Builder
    {
        return DB::table('incoming_transfer_events as s')
            ->whereIn('s.network', ['tron', 'ethereum'])
            ->where('s.status', $credit ? 'verified' : 'observed')
            ->whereExists(function (Builder $q) use ($credit) {
                $q->selectRaw('1')->from('merchant_wallets as w')
                    ->whereColumn('w.network', 's.network')
                    ->when($credit, fn (Builder $q) => $q->where('w.status', 1))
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

    /** Source rows are durable even if discovery or queue insertion fails. */
    public function undiscovered(string $kind, ?string $network, int $limit): iterable
    {
        $query = match ($kind) {
            self::VERIFY => $this->incoming(),
            self::CREDIT => $this->incoming(true),
            self::RECONCILE => $this->outgoing(),
            self::CALLBACK => $this->callbacks(),
            default => throw new InvalidArgumentException('Unknown processing kind.'),
        };
        if ($kind !== self::CALLBACK) {
            $query->where('s.network', $network);
        }
        $cast = DB::connection()->getDriverName() === 'sqlite' ? 'TEXT' : 'CHAR';
        $query->whereNotExists(function (Builder $q) use ($kind, $cast) {
            $q->selectRaw('1')->from('merchant_processing_tasks as t')
                ->where('t.kind', $kind)->whereRaw("t.subject_id = CAST(s.id AS $cast)");
        });

        return $query->orderBy('s.created_at')->orderBy('s.id')->limit($limit)->get(['s.id']);
    }

    /** Never broadcasts funds or changes available/commission balances. */
    public function execute(string $kind, string $subjectId): string
    {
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
