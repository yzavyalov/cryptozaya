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
        return self::SUCCESS;
    }
}
