<?php
namespace App\Console\Commands;

use App\Services\Operations\Payouts\MerchantPayoutPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class InspectMerchantPayouts extends Command
{
    protected $signature='merchant:payouts {merchant? : Merchant ID}';
    protected $description='Inspect queued merchant payouts, holds and journal states without sending transactions';

    public function handle(): int
    {
        $merchant=$this->argument('merchant')===null?null:(int)$this->argument('merchant');
        if ($merchant!==null && $merchant<1) return self::FAILURE;
        foreach (['Intake'=>MerchantPayoutPolicy::enabled(),'Execution'=>MerchantPayoutPolicy::executionEnabled(),
            'Broadcast'=>MerchantPayoutPolicy::broadcastEnabled(),'Recovery'=>MerchantPayoutPolicy::recoveryEnabled()] as $label=>$enabled)
            $this->info($label.': '.($enabled?'enabled':'disabled'));
        $rows=DB::table('merchant_payout_requests as r')->leftJoin('outgoing_transfer_attempts as o','o.id','=','r.id')
            ->leftJoin('merchant_payout_reservations as h','h.id','=','r.reservation_id')->when($merchant!==null,fn($q)=>$q->where('r.merchant_id',$merchant))
            ->orderByDesc('r.created_at')->limit(100)->get(['r.id','r.merchant_id','r.network','r.asset','r.amount_units','r.state','h.state as hold_state',
                'o.status','o.tx_hash','r.broadcast_claimed_at','r.failure_code']);
        $this->table(['Request','Merchant','Network','Asset','Units','State','Hold','Operation','Hash','Claimed','Code'],
            $rows->map(fn($r)=>[$r->id,$r->merchant_id,$r->network,$r->asset,$r->amount_units,$r->state,$r->hold_state,
                $r->status,$r->tx_hash,$r->broadcast_claimed_at,$r->failure_code])->all());
        return self::SUCCESS;
    }
}
