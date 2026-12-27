<?php

namespace App\Console\Commands;

use App\Services\Operations\Sweep\MerchantSweepPlanner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class InspectMerchantSweepPlans extends Command
{
    protected $signature = 'merchant:sweep-plans';
    protected $description = 'Read-only merchant sweep reservation and quote status';

    public function handle(): int
    {
        $floor = MerchantSweepPlanner::floor();
        $this->info('Planning: '.(config('merchant_processing.sweep_planning') ? 'enabled' : 'disabled'));
        $this->info('Execution: '.(config('merchant_processing.sweep_execution') ? 'enabled' : 'disabled'));
        $this->info('Broadcast: '.(config('merchant_processing.sweep_broadcast') ? 'enabled' : 'disabled'));
        $this->info('First eligible credit ID: '.($floor ?? 'not configured'));
        $credits = DB::table('incoming_transfer_credits')->where('wallet_type','merchant')->whereNotNull('merchant_transaction_id');
        $this->info('Merchant receipts: '.$credits->count());
        $this->info('Highest merchant receipt ID: '.($credits->max('id') ?? 'none'));
        if ($floor !== null) {
            $this->info('Receipts below configured boundary: '.(clone $credits)->where('id','<',$floor)->count());
        }
        $this->table(['Network','Asset','State','Batches'], DB::table('merchant_sweep_batches')
            ->selectRaw('network, asset, state, COUNT(*) AS total')
            ->groupBy('network','asset','state')->orderBy('network')->orderBy('asset')->orderBy('state')
            ->get()->map(fn ($r) => [$r->network,$r->asset,$r->state,$r->total])->all());

        if (Schema::hasTable('merchant_sweep_transfers')) {
            $rows = DB::table('merchant_sweep_transfers as t')->join('outgoing_transfer_attempts as o','o.id','=','t.id')
                ->selectRaw('o.network, t.purpose, o.status, COUNT(*) AS total')
                ->groupBy('o.network','t.purpose','o.status')->orderBy('o.network')->orderBy('t.purpose')->orderBy('o.status')->get();
            $this->table(['Network','Purpose','Transfer state','Count'],$rows->map(fn ($r)=>[$r->network,$r->purpose,$r->status,$r->total])->all());
            // Only metadata is displayed. Never print signed payloads or wallet keys.
            $pending = DB::table('merchant_sweep_transfers as t')->join('outgoing_transfer_attempts as o','o.id','=','t.id')
                ->whereNotNull('o.active_sender')->orderBy('t.created_at')->limit(30)
                ->get(['o.id','t.sweep_batch_id','o.status','o.tx_hash','t.broadcast_claimed_at']);
            $this->table(['Operation','Batch','Status','Expected hash','Claimed'], $pending
                ->map(fn ($r)=>[$r->id,$r->sweep_batch_id,$r->status,$r->tx_hash??'-',$r->broadcast_claimed_at??'-'])->all());
        }

        return self::SUCCESS;
    }
}
