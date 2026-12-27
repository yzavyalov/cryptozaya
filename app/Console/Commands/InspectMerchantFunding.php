<?php
namespace App\Console\Commands;

use App\Services\Operations\Funding\MerchantFundingPolicy;
use App\Services\Operations\Funding\MerchantFundingRequests;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class InspectMerchantFunding extends Command
{
    protected $signature='merchant:funding {merchant? : Merchant ID} {--network=} {--asset=} {--amount=} {--request-id=} {--minimum=} {--target=} {--auto= : on or off} {--cancel=}';
    protected $description='Inspect payout wallet funding or explicitly configure, register or cancel a request (no direct broadcast)';

    public function handle(MerchantFundingRequests $service): int
    {
        $this->info('Planning: '.(MerchantFundingPolicy::enabled()?'enabled':'disabled'));
        $this->info('Execution: '.(MerchantFundingPolicy::executionEnabled()?'enabled':'disabled'));
        $this->info('Broadcast: '.(config('merchant_processing.funding_broadcast')===true?'enabled':'disabled'));
        $merchant=$this->argument('merchant')===null?null:(int)$this->argument('merchant');
        $amount=$this->option('amount'); $auto=$this->option('auto'); $cancel=$this->option('cancel');
        $network=$this->option('network'); $asset=$this->option('asset');
        $actions=count(array_filter([$amount,$auto,$cancel],fn($v)=>$v!==null));
        if ($actions>1 || ($merchant!==null && $merchant<1)) { $this->error('Specify one action and valid merchant.'); return self::FAILURE; }
        try {
            if ($actions && !$merchant) throw new \RuntimeException('Merchant required.');
            if ($amount!==null) {
                if (!$network || !$asset || !$this->option('request-id')) throw new \RuntimeException('Network, asset and request ID required.');
                $r=$service->manual($merchant,$network,$asset,$amount,$this->option('request-id'));
                $this->info('Funding request: '.$r->id);
            }
            if ($auto!==null) {
                if (!$network||!$asset||!in_array($auto,['on','off'],true)) throw new \RuntimeException('Network, asset and on/off required.');
                if ($auto==='off' && $this->option('minimum')===null && $this->option('target')===null) {
                    $service->disable($merchant,$network,$asset);
                } else {
                    if ($this->option('minimum')===null||$this->option('target')===null) throw new \RuntimeException('Minimum and target required.');
                    $this->info('Policy: '.$service->configure($merchant,$network,$asset,$this->option('minimum'),$this->option('target'),$auto==='on'));
                }
            }
            if ($cancel!==null && !$service->cancel($merchant,$cancel)) throw new \RuntimeException('Request cannot be cancelled.');
        } catch (Throwable) { $this->error('Funding action rejected; inspect ownership, configuration and outstanding requests.'); return self::FAILURE; }
        $q=DB::table('merchant_funding_policies')->when($merchant!==null,fn($q)=>$q->where('merchant_id',$merchant))->orderBy('id')->limit(200)->get();
        $this->table(['Merchant','Network','Asset','Automatic','Minimum units','Target units','Next check'],
            $q->map(fn($r)=>[$r->merchant_id,$r->network,$r->asset,$r->automatic?'yes':'no',$r->minimum_units,$r->target_units,$r->next_check_at])->all());
        $rows=DB::table('merchant_funding_requests as r')->leftJoin('merchant_funding_transfers as t','t.funding_request_id','=','r.id')
            ->leftJoin('outgoing_transfer_attempts as o','o.id','=','t.id')->when($merchant!==null,fn($q)=>$q->where('r.merchant_id',$merchant))
            ->orderByDesc('r.created_at')->limit(100)->get(['r.id','r.merchant_id','r.network','r.asset','r.kind','r.amount_units','r.state','o.status','o.tx_hash']);
        $this->table(['Request','Merchant','Network','Asset','Kind','Units','State','Operation','Hash'],
            $rows->map(fn($r)=>[$r->id,$r->merchant_id,$r->network,$r->asset,$r->kind,$r->amount_units,$r->state,$r->status,$r->tx_hash])->all());
        return self::SUCCESS;
    }
}
