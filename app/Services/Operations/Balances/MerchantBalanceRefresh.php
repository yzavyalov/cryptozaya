<?php

namespace App\Services\Operations\Balances;

use App\Services\Operations\OutgoingPreflight;
use App\Services\Merchants\MerchantFinanceAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;

final class MerchantBalanceRefresh
{
    public function __construct(private MerchantBalanceProvider $provider) {}

    /** Durable request per wallet and asset; repeated scheduling returns existing ID. No RPC. */
    public function request(int $merchantId,int $walletId,string $asset,?int $actor=null): string
    {
        if (!MerchantBalancePolicy::refreshEnabled()) throw new \RuntimeException('Balance refresh disabled.');
        return DB::transaction(function () use ($merchantId,$walletId,$asset,$actor) {
            $wallet=MerchantBalancePolicy::wallet($merchantId,$walletId);
            MerchantFinanceAccess::assertLocked($actor,$merchantId);
            if (!$wallet || !isset(MerchantBalancePolicy::assets($wallet->network)[$asset])) throw new \RuntimeException('Wallet unavailable.');
            $key=hash('sha256',$walletId.':'.$asset);
            $existing=DB::table('merchant_balance_refreshes')->where('active_key',$key)->lockForUpdate()->first();
            if ($existing) {
                if (!$this->matches($wallet,$existing) || $existing->state!=='pending') throw new \RuntimeException('Refresh identity changed.');
                return $existing->id;
            }
            $id=(string)Str::uuid();
            DB::table('merchant_balance_refreshes')->insert([
                'id'=>$id,'merchant_id'=>$merchantId,'wallet_id'=>$walletId,'network'=>$wallet->network,'address'=>$wallet->address,
                'wallet_role'=>$wallet->status,'asset'=>$asset,'state'=>'pending','active_key'=>$key,'created_at'=>now(),'updated_at'=>now(),
            ]);
            return $id;
        },3);
    }

    private function matches(object $wallet,object $row): bool
    {
        return (int)$wallet->id===(int)$row->wallet_id && (int)$wallet->merchant_id===(int)$row->merchant_id
            && $wallet->network===$row->network && $wallet->address===$row->address && (int)$wallet->status===(int)$row->wallet_role
            && isset(MerchantBalancePolicy::assets($wallet->network)[$row->asset]);
    }

    private function terminal(object $row,string $state): string
    {
        DB::table('merchant_balance_refreshes')->where('id',$row->id)->update(['state'=>$state,'active_key'=>null,'updated_at'=>now()]);
        return $state;
    }

    public function process(string $id): string
    {
        if (!MerchantBalancePolicy::refreshEnabled() || DB::transactionLevel()!==0) return 'retry';
        $row=DB::table('merchant_balance_refreshes')->where('id',$id)->first();
        if (!$row || $row->state==='review') return 'review';
        if ($row->state==='done') return 'done';
        if ($row->state!=='pending') return 'review';
        $eligible=DB::transaction(function () use ($row) {
            $wallet=MerchantBalancePolicy::wallet((int)$row->merchant_id,(int)$row->wallet_id);
            $current=DB::table('merchant_balance_refreshes')->where('id',$row->id)->lockForUpdate()->first();
            if (!$current || $current->state!=='pending') return false;
            if (!$wallet || !$this->matches($wallet,$current) || !$this->matches($wallet,$row) || $current->asset!==$row->asset) {
                $this->terminal($current,'review'); return false;
            }
            return true;
        },3);
        if (!$eligible) return DB::table('merchant_balance_refreshes')->where('id',$id)->value('state')==='done'?'done':'review';
        $observed=now();
        $units=OutgoingPreflight::integer($this->provider->read($row->network,$row->asset,$row->address));
        // Slow or stale provider responses are discarded; retain previous observation on error.
        if ($observed->lt(now()->subSeconds(MerchantBalancePolicy::snapshotSeconds()))) return 'retry';
        return DB::transaction(function () use ($row,$observed,$units) {
            $wallet=MerchantBalancePolicy::wallet((int)$row->merchant_id,(int)$row->wallet_id);
            $current=DB::table('merchant_balance_refreshes')->where('id',$row->id)->lockForUpdate()->first();
            if (!$current || $current->state==='review') return 'review';
            if ($current->state==='done') return 'done';
            if (!$wallet || !$this->matches($wallet,$current) || !$this->matches($wallet,$row) || $current->asset!==$row->asset) return $this->terminal($current,'review');
            $prior=DB::table('merchant_wallet_balance_snapshots')->where('wallet_id',$row->wallet_id)->where('asset',$row->asset)->lockForUpdate()->first();
            if ($prior && Carbon::parse($prior->observed_at)->gt($observed)) return $this->terminal($current,'done');
            DB::table('merchant_wallet_balance_snapshots')->updateOrInsert(['wallet_id'=>$row->wallet_id,'asset'=>$row->asset],[
                'merchant_id'=>$row->merchant_id,'refresh_id'=>$row->id,'network'=>$row->network,'address'=>$row->address,
                'wallet_role'=>$row->wallet_role,'balance_units'=>$units,'observed_at'=>$observed,'updated_at'=>now(),'created_at'=>$prior?->created_at??now(),
            ]);
            return $this->terminal($current,'done');
        },3);
    }
}
