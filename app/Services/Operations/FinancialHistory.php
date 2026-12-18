<?php

namespace App\Services\Operations;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class FinancialHistory
{
    /** No legacy row is treated as verified evidence. No balance is derived here. */
    public function query(int $userId, bool $admin, array $filters): Builder
    {
        $kind = $filters['kind'] ?? 'outgoing';
        $wallet = $filters['wallet'] ?? null;
        if ($kind === 'incoming') {
            $q = $this->incoming($userId, $admin);
            if ($wallet !== null) $q->where('e.wallet_id',$wallet)->where('e.wallet_type','manual');
            $prefix = 'e.';
        } elseif ($kind === 'legacy') {
            $q = DB::table('transactions as t')->leftJoin('currencies as cur','cur.id','=','t.currency_id')
                ->select('t.id','t.network','t.wallet_from as sender','t.wallet_to as recipient','t.sum as amount','cur.name as asset','t.created_at')
                ->selectRaw("'historical' as status, NULL as tx_hash");
            if (!$admin || $wallet !== null) {
                // Both networks must match; TRON addresses are case-sensitive even on MySQL.
                $q->whereExists(function (Builder $w) use ($userId,$admin,$wallet) {
                    $w->selectRaw('1')->from('wallets as w')->whereColumn('w.network','t.network')
                        ->where(function (Builder $match) {
                            foreach (['wallet_from','wallet_to'] as $field) {
                                $match->orWhere(function (Builder $a) use ($field) {
                                    $a->where(function (Builder $eth) use ($field) {
                                        $eth->where('t.network','ethereum')->whereRaw("LOWER(w.number) = LOWER(t.$field)");
                                    })->orWhere(function (Builder $tron) use ($field) {
                                        $tron->where('t.network','tron')->whereRaw("HEX(w.number) = HEX(t.$field)");
                                    });
                                });
                            }
                        });
                    if (!$admin) $w->where('w.user_id',$userId);
                    if ($wallet !== null) $w->where('w.id',$wallet);
                });
            }
            if (!empty($filters['status']) && $filters['status'] !== 'historical') $q->whereRaw('1 = 0');
            if (!empty($filters['asset'])) {
                $names = match ($filters['asset']) {
                    'USDT' => ['USDT (trc20)','USDT (erc20)'],
                    'USDC' => ['USDC (trc20)','USDC (erc20)'],
                    default => [$filters['asset']],
                };
                $q->whereIn('cur.name',$names);
            }
            $prefix = 't.';
        } else {
            $q = DB::table('outgoing_transfer_attempts as o')
                ->select('o.id','o.network','o.asset','o.status','o.sender','o.recipient','o.amount','o.tx_hash','o.created_at','o.wallet_id','o.wallet_type');
            if (!$admin) $q->where('o.user_id',$userId)->where('o.source','manual')->where('o.wallet_type','wallet');
            if ($wallet !== null) $q->where('o.wallet_id',$wallet)->where('o.wallet_type','wallet');
            $prefix = 'o.';
        }
        foreach (['network','status','asset'] as $field) {
            if ($kind === 'legacy' && $field !== 'network') continue;
            if (!empty($filters[$field])) $q->where($prefix.$field,$filters[$field]);
        }
        if (!empty($filters['date_from'])) $q->where($prefix.'created_at','>=',$filters['date_from'].' 00:00:00');
        if (!empty($filters['date_to'])) $q->where($prefix.'created_at','<',\Illuminate\Support\Carbon::parse($filters['date_to'])->addDay()->toDateString());
        if (!empty($filters['recipient'])) {
            $column = $kind === 'legacy' ? 't.wallet_to' : $prefix.'recipient';
            $address = $filters['recipient'];
            $q->where(function (Builder $a) use ($column,$address,$prefix) {
                $a->where(function (Builder $eth) use ($column,$address,$prefix) {
                    $eth->where($prefix.'network','ethereum')->whereRaw("LOWER($column) = ?",[strtolower($address)]);
                })->orWhere(function (Builder $tron) use ($column,$address,$prefix) {
                    $tron->where($prefix.'network','tron')->whereRaw("HEX($column) = HEX(?)",[$address]);
                });
            });
        }
        return $q->orderByDesc($prefix.'created_at')->orderByDesc($prefix.'id');
    }

    /**
     * Personal history only: show the receiving side of an already confirmed
     * internal transfer even when the independent incoming scanner has not
     * processed it yet. This is a read-only projection, never a credit.
     */
    private function incoming(int $userId, bool $admin): Builder
    {
        $events = DB::table('incoming_transfer_events as i')
            ->leftJoin('incoming_transfer_credits as c','c.incoming_transfer_event_id','=','i.id')
            ->select('i.id','i.network','i.asset','i.status','i.sender','i.recipient',
                'i.amount_units','i.decimals','i.tx_hash','i.event_key','i.created_at',
                'c.wallet_id','c.wallet_type')
            ->selectRaw("NULL as amount, 'event' as origin");

        if (!$admin) {
            $events->where('c.user_id',$userId)->where('c.wallet_type','manual')->where('i.status','credited');

            $walletMatch = $this->sameAddress('o.network','w.number','o.recipient');
            $senderMatch = $this->sameAddress('o.network','s.number','o.sender');
            $duplicateMatch = $this->sameAddress('o.network','w2.number','w.number');
            $creditSenderMatch = $this->sameAddress('o.network','d.sender','o.sender');
            $creditRecipientMatch = $this->sameAddress('o.network','d.recipient','o.recipient');
            // Incoming hashes are stored without the 0x prefix, unlike ETH outgoing hashes.
            $hash = "LOWER(CASE WHEN LOWER(SUBSTR(o.tx_hash,1,2)) = '0x' THEN SUBSTR(o.tx_hash,3) ELSE o.tx_hash END)";
            $units = $this->outgoingUnitsSql();

            $internal = DB::table('outgoing_transfer_attempts as o')
                ->join('wallets as s','s.id','=','o.wallet_id')
                ->join('wallets as w', function ($join) use ($walletMatch) {
                    $join->on('w.network','=','o.network')->on('w.user_id','=','o.user_id')
                        ->whereRaw($walletMatch);
                })
                ->where('o.user_id',$userId)->where('o.source','manual')->where('o.wallet_type','wallet')
                ->where('o.status','confirmed')->whereNotNull('o.tx_hash')->where('o.tx_hash','<>','')
                ->whereColumn('s.user_id','o.user_id')->whereColumn('s.network','o.network')
                ->whereRaw($senderMatch)
                // Never guess which wallet owns an address if duplicate records exist.
                ->whereNotExists(function (Builder $q) use ($duplicateMatch) {
                    $q->selectRaw('1')->from('wallets as w2')
                        ->whereColumn('w2.network','o.network')->whereColumn('w2.id','<>','w.id')
                        ->whereRaw($duplicateMatch);
                })
                // A credited event takes precedence, but only if it represents
                // the same transfer (including exact integer token units).
                ->whereNotExists(function (Builder $q) use ($creditSenderMatch,$creditRecipientMatch,$hash,$units) {
                    $q->selectRaw('1')->from('incoming_transfer_events as d')
                        ->join('incoming_transfer_credits as dc','dc.incoming_transfer_event_id','=','d.id')
                        ->where('d.status','credited')->where('dc.wallet_type','manual')
                        ->whereColumn('dc.user_id','o.user_id')->whereColumn('dc.wallet_id','w.id')
                        ->whereColumn('d.network','o.network')->whereColumn('d.asset','o.asset')
                        ->whereRaw("LOWER(d.tx_hash) = $hash")
                        ->whereRaw($creditSenderMatch)->whereRaw($creditRecipientMatch)
                        ->whereRaw("d.decimals = CASE WHEN o.asset = 'ETH' THEN 18 ELSE 6 END")
                        ->whereRaw("HEX(d.amount_units) = HEX($units)");
                })
                ->select('o.id','o.network','o.asset','o.status','o.sender','o.recipient')
                ->selectRaw('NULL as amount_units, NULL as decimals')
                ->addSelect('o.tx_hash')
                ->selectRaw('NULL as event_key')
                ->addSelect('o.created_at','w.id as wallet_id')
                ->selectRaw("'manual' as wallet_type, o.amount as amount, 'internal' as origin");

            $events->unionAll($internal);
        }

        // All filters and pagination apply after combining both read sources.
        return DB::query()->fromSub($events,'e')->select('e.*');
    }

    private function sameAddress(string $network, string $left, string $right): string
    {
        return "(($network = 'ethereum' AND LOWER($left) = LOWER($right)) OR "
            ."($network = 'tron' AND HEX($left) = HEX($right)))";
    }

    /**
     * Convert the stored exact decimal into integer units using strings.
     * MySQL/MariaDB DECIMAL is exact; SQLite fixtures use TEXT amounts.
     * No floating point casts, multiplication or rounding in the comparison.
     */
    private function outgoingUnitsSql(): string
    {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $amount = $sqlite ? 'CAST(o.amount AS TEXT)' : 'CAST(o.amount AS CHAR)';
        $point = "INSTR($amount,'.')";
        $whole = "CASE WHEN $point = 0 THEN $amount ELSE SUBSTR($amount,1,$point - 1) END";
        $fraction = "CASE WHEN $point = 0 THEN '' ELSE SUBSTR($amount,$point + 1) END";
        $zeros = "'000000000000000000'";
        $padded = $sqlite ? "($fraction || $zeros)" : "CONCAT($fraction,$zeros)";
        $digits = "CASE WHEN o.asset = 'ETH' THEN 18 ELSE 6 END";
        $part = "SUBSTR($padded,1,$digits)";
        $combined = $sqlite ? "($whole || $part)" : "CONCAT($whole,$part)";
        $trimmed = $sqlite ? "LTRIM($combined,'0')" : "TRIM(LEADING '0' FROM $combined)";
        return "COALESCE(NULLIF($trimmed,''),'0')";
    }

}
