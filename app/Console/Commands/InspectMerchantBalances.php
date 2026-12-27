<?php

namespace App\Console\Commands;

use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\Balances\MerchantBalanceRefresh;
use App\Services\Operations\Balances\MerchantBalanceReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class InspectMerchantBalances extends Command
{
    protected $signature='merchant:balances {merchant? : Merchant ID} {--refresh : Register read-only refresh work} {--after-wallet=0 : Start after wallet ID} {--limit=100 : Maximum wallets to schedule}';
    protected $description='Inspect exact merchant balance observations and reservations; optionally register read-only queue work';

    public function handle(MerchantBalanceReport $report,MerchantBalanceRefresh $refresh): int
    {
        $this->info('Refresh: '.(MerchantBalancePolicy::refreshEnabled()?'enabled':'disabled'));
        $this->info('Payout reservations: '.(MerchantBalancePolicy::reservationEnabled()?'enabled':'disabled'));
        $this->info('Snapshot freshness seconds: '.MerchantBalancePolicy::snapshotSeconds());
        $this->info('Observations only; not payout authorization. Amounts in minimal units.');
        if ($this->argument('merchant')===null) {
            if ($this->option('refresh')) { $this->error('Specify a merchant ID.'); return self::FAILURE; }
            $rows=DB::table('merchant_balance_refreshes')->selectRaw('network,state,COUNT(*) AS total')->groupBy('network','state')->get();
            $this->table(['Network','Refresh state','Count'],$rows->map(fn($r)=>[$r->network,$r->state,$r->total])->all());
            $rows=DB::table('merchant_payout_reservations')->selectRaw('network,state,COUNT(*) AS total')->groupBy('network','state')->get();
            $this->table(['Network','Reservation state','Count'],$rows->map(fn($r)=>[$r->network,$r->state,$r->total])->all());
            return self::SUCCESS;
        }
        $id=(int)$this->argument('merchant');
        if ($id<1 || !DB::table('merchants')->where('id',$id)->exists()) { $this->error('Merchant unavailable.'); return self::FAILURE; }
        if ($this->option('refresh')) {
            if (!MerchantBalancePolicy::refreshEnabled()) { $this->error('Balance refresh disabled.'); return self::FAILURE; }
            $limit=max(1,min(250,(int)$this->option('limit')));
            $wallets=DB::table('merchant_wallets')->where('merchant_id',$id)->whereIn('status',[1,2,3])
                ->whereIn('network',['tron','ethereum'])->where('id','>',max(0,(int)$this->option('after-wallet')))->orderBy('id')->limit($limit)->get(['id','network']);
            $count=0; $invalid=0;
            foreach ($wallets as $wallet) foreach (MerchantBalancePolicy::assets($wallet->network) as $asset=>$d) {
                try { $refresh->request($id,(int)$wallet->id,$asset); ++$count; }
                catch (\Throwable) { ++$invalid; }
            }
            $this->info("Registered or already pending: $count; unavailable: $invalid");
            if ($wallets->isNotEmpty()) $this->info('Last wallet ID: '.$wallets->last()->id);
        }
        $rows=$report->report($id);
        $show=fn($v)=>$v??'unknown';
        $this->table(['Network','Asset','Deposit','Main','Payout','Total','Fresh/All'],array_map(fn($r)=>[
            $r['network'],$r['asset'],$show($r['deposit_observed_units']),$show($r['main_observed_units']),$show($r['payout_observed_units']),
            $show($r['observed_total_units']),array_sum($r['fresh_count']).'/'.array_sum($r['wallet_count']),
        ],$rows));
        $this->table(['Network','Asset','Fees due','Payout holds','Gas holds','Sweep holds','Open sends','Known send units','Unknown send amounts','Payout available estimate','Deficit'],
            array_map(fn($r)=>[$r['network'],$r['asset'],$r['fee_due_units'],$r['payout_reserved_units'],$r['gas_reserved_units'],$r['sweep_reserved_units'],
                $r['outgoing_count'],$r['outgoing_known_units'],$r['outgoing_unknown_count'],$show($r['payout_available_estimate_units']),$show($r['payout_deficit_units'])],$rows));
        return self::SUCCESS;
    }
}
