<?php

namespace App\Console\Commands;

use App\Services\Operations\Fees\MerchantFeePolicy;
use App\Services\Operations\Sweep\ExactUnits;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class InspectMerchantFees extends Command
{
    protected $signature='merchant:fees';
    protected $description='Inspect merchant service fee accounting (read only)';

    public function handle(): int
    {
        $this->info('Accrual: '.(config('merchant_processing.fee_accrual')?'enabled':'disabled'));
        $this->info('Planning: '.(config('merchant_processing.fee_planning')?'enabled':'disabled'));
        $this->info('Execution: '.(config('merchant_processing.fee_execution')?'enabled':'disabled'));
        $this->info('Broadcast: '.(config('merchant_processing.fee_broadcast')?'enabled':'disabled'));
        $this->info('First eligible event: '.(MerchantFeePolicy::eventFloor()??'not configured'));
        $this->info('First eligible sweep credit: '.(MerchantFeePolicy::creditFloor()??'not configured'));
        $this->info('TRON fee wallet: '.(MerchantFeePolicy::serviceAddress('tron')===null?'not configured':'configured'));
        $this->info('Ethereum fee wallet: '.(MerchantFeePolicy::serviceAddress('ethereum')===null?'not configured':'configured'));
        $totals=[];
        foreach (DB::table('merchant_fee_entries as e')->join('merchant_fee_accounts as a','a.id','=','e.fee_account_id')
            ->select(['a.merchant_id','a.network','a.asset','e.classification','e.state','e.fee_units'])->orderBy('e.id')->cursor() as $row) {
            $key=implode(':',[$row->merchant_id,$row->network,$row->asset,$row->classification,$row->state]);
            if (!isset($totals[$key])) $totals[$key]=[$row->merchant_id,$row->network,$row->asset,$row->classification,$row->state,0,'0'];
            ++$totals[$key][5];
            $totals[$key][6]=ExactUnits::add($totals[$key][6],$row->fee_units);
        }
        $this->table(['Merchant','Network','Asset','Class','State','Entries','Fee minimal units'],array_values($totals));
        $batches=DB::table('merchant_fee_batches')->selectRaw('network,asset,kind,state,COUNT(*) AS total')
            ->groupBy('network','asset','kind','state')->orderBy('network')->orderBy('asset')->get();
        $this->table(['Network','Asset','Kind','State','Batches'],$batches->map(fn($r)=>[$r->network,$r->asset,$r->kind,$r->state,$r->total])->all());
        if (\Illuminate\Support\Facades\Schema::hasTable('merchant_fee_transfers')) {
            $rows=DB::table('merchant_fee_transfers as t')->join('outgoing_transfer_attempts as o','o.id','=','t.id')
                ->selectRaw('o.network,o.status,COUNT(*) AS total')->groupBy('o.network','o.status')->get();
            $this->table(['Network','Transfer status','Count'],$rows->map(fn($r)=>[$r->network,$r->status,$r->total])->all());
            $rows=DB::table('merchant_fee_transfers as t')->join('outgoing_transfer_attempts as o','o.id','=','t.id')
                ->whereNotIn('o.status',['confirmed','failed'])->limit(100)->get(['o.id','t.fee_batch_id','o.status','o.tx_hash','t.broadcast_claimed_at']);
            $this->table(['Operation','Batch','Status','Expected hash','Claimed'],$rows->map(fn($r)=>[$r->id,$r->fee_batch_id,$r->status,$r->tx_hash,$r->broadcast_claimed_at])->all());
        }
        return self::SUCCESS;
    }
}
