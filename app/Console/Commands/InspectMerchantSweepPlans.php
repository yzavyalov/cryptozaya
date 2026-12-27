<?php

namespace App\Console\Commands;

use App\Services\Operations\Sweep\MerchantSweepPlanner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class InspectMerchantSweepPlans extends Command
{
    protected $signature = 'merchant:sweep-plans';
    protected $description = 'Read-only merchant sweep reservation and quote status';

    public function handle(): int
    {
        $floor = MerchantSweepPlanner::floor();
        $this->info('Planning: '.(config('merchant_processing.sweep_planning') ? 'enabled' : 'disabled'));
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

        return self::SUCCESS;
    }
}
