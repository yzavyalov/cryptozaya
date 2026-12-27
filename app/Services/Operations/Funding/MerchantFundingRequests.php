<?php
namespace App\Services\Operations\Funding;

use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Merchants\MerchantFinanceAccess;
use App\Services\Operations\Balances\MerchantPayoutReservations;
use App\Services\Operations\Ledger\MerchantFinalizedBalanceProvider;
use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\Sweep\ExactUnits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class MerchantFundingRequests
{
    public function __construct(private MerchantFinalizedBalanceProvider $balances) {}

    private function requireEnabled(): void
    {
        if (!MerchantFundingPolicy::enabled() || DB::transactionLevel()!==0) throw new RuntimeException('Funding planning disabled or invalid context.');
    }

    private function base(object $main,object $payout,string $asset): array
    {
        return ['merchant_id'=>$main->merchant_id,'network'=>$main->network,'asset'=>$asset,'main_wallet_id'=>$main->id,
            'payout_wallet_id'=>$payout->id,'main_address'=>$main->address,'payout_address'=>$payout->address];
    }

    private function insert(array $base,array $fields): object
    {
        $id=(string)Str::uuid();
        DB::table('merchant_funding_requests')->insert($base+$fields+['id'=>$id,'active_wallet_id'=>$base['main_wallet_id'],
            'created_at'=>now(),'updated_at'=>now()]);
        return DB::table('merchant_funding_requests')->where('id',$id)->first();
    }

    public function manual(int $merchant,string $network,string $asset,string $amount,string $request,?int $actor=null): object
    {
        $this->requireEnabled();
        if ($request==='' || strlen($request)>255) throw new RuntimeException('Invalid request ID.');
        return DB::transaction(function () use ($merchant,$network,$asset,$amount,$request,$actor) {
            [$main,$payout]=MerchantFundingPolicy::wallets($merchant,$network);
            MerchantFinanceAccess::assertLocked($actor,$merchant);
            $units=MerchantFundingPolicy::units($network,$asset,$amount,$payout->address);
            $key=hash('sha256',$request);
            $old=DB::table('merchant_funding_requests')->where('merchant_id',$merchant)->where('request_key',$key)->lockForUpdate()->first();
            if ($old) {
                if ($old->kind!=='manual' || $old->asset!==$asset || $old->amount_units!==$units
                    || !MerchantFundingPolicy::identity($old,[$main,$payout])) throw new RuntimeException('Funding request conflict.');
                return $old;
            }
            if (DB::table('merchant_funding_requests')->where('active_wallet_id',$main->id)->exists()) throw new RuntimeException('Funding already pending.');
            return $this->insert($this->base($main,$payout,$asset),['kind'=>'manual','request_key'=>$key,'amount_units'=>$units,'state'=>'planned']);
        },3);
    }

    public function configure(int $merchant,string $network,string $asset,string $minimum,string $target,bool $automatic,?int $actor=null,?int $expectedRevision=null): int
    {
        $this->requireEnabled();
        return DB::transaction(function () use ($merchant,$network,$asset,$minimum,$target,$automatic,$actor,$expectedRevision) {
            [$main,$payout]=MerchantFundingPolicy::wallets($merchant,$network);
            MerchantFinanceAccess::assertLocked($actor,$merchant);
            $min=MerchantFundingPolicy::units($network,$asset,$minimum,$payout->address);
            $max=MerchantFundingPolicy::units($network,$asset,$target,$payout->address);
            if ($min===$max || !OutgoingPreflight::sufficient($max,$min)) throw new RuntimeException('Target must exceed minimum.');
            $base=$this->base($main,$payout,$asset);
            $old=DB::table('merchant_funding_policies')->where('merchant_id',$merchant)->where('network',$network)->where('asset',$asset)->lockForUpdate()->first();
            if ($actor!==null && ($expectedRevision===null || $expectedRevision!==(int)($old->revision??0))) throw new RuntimeException('Funding policy changed; reload.');
            $fields=$base+['minimum_units'=>$min,'target_units'=>$max,'automatic'=>$automatic,'next_check_at'=>now(),'updated_at'=>now()];
            if ($old) {
                if (!MerchantFundingPolicy::identity($old,[$main,$payout])) throw new RuntimeException('Policy wallet identity changed.');
                DB::table('merchant_funding_policies')->where('id',$old->id)->update($fields+['revision'=>(int)$old->revision+1]);
                if (!$automatic) $this->cancelUnclaimed((int)$old->id);
                return (int)$old->id;
            }
            return (int)DB::table('merchant_funding_policies')->insertGetId($fields+['created_at'=>now()]);
        },3);
    }

    /** Emergency off is permitted even if planning has been disabled globally. */
    public function disable(int $merchant,string $network,string $asset,?int $actor=null): void
    {
        DB::transaction(function () use ($merchant,$network,$asset,$actor) {
            DB::table('merchants')->where('id',$merchant)->lockForUpdate()->first(['id']);
            MerchantFinanceAccess::assertLocked($actor,$merchant);
            $p=DB::table('merchant_funding_policies')->where('merchant_id',$merchant)->where('network',$network)->where('asset',$asset)->lockForUpdate()->first();
            if (!$p) throw new RuntimeException('Funding policy unavailable.');
            DB::table('merchant_funding_policies')->where('id',$p->id)->update(['automatic'=>false,'revision'=>(int)$p->revision+1,'updated_at'=>now()]);
            $this->cancelUnclaimed((int)$p->id);
        },3);
    }

    private function cancelUnclaimed(int $policy): void
    {
        $rows=DB::table('merchant_funding_requests')->where('policy_id',$policy)->whereIn('state',['checking','planned'])->lockForUpdate()->get();
        foreach ($rows as $r) if (!DB::table('merchant_funding_transfers')->where('funding_request_id',$r->id)->exists()) self::finish($r,'cancelled');
    }

    /** No provider work in the scheduler. One durable check per main wallet. */
    public function registerDue(int $limit): int
    {
        if (!MerchantFundingPolicy::enabled() || DB::transactionLevel()!==0) return 0;
        $ids=DB::table('merchant_funding_policies')->where('automatic',true)->where('next_check_at','<=',now())
            ->orderBy('next_check_at')->orderBy('id')->limit($limit)->pluck('id');
        $count=0;
        foreach ($ids as $id) {
            $count+=DB::transaction(function () use ($id) {
                $read=DB::table('merchant_funding_policies')->where('id',$id)->first();
                if (!$read) return 0;
                // Merchant lock precedes policy lock, including concurrent configuration/manual request.
                DB::table('merchants')->where('id',$read->merchant_id)->lockForUpdate()->first(['id']);
                $p=DB::table('merchant_funding_policies')->where('id',$id)->where('automatic',true)->where('next_check_at','<=',now())->lockForUpdate()->first();
                if (!$p) return 0;
                DB::table('merchant_funding_policies')->where('id',$id)->update(['next_check_at'=>now()->addMinutes(2),'updated_at'=>now()]);
                if (DB::table('merchant_funding_requests')->where('active_wallet_id',$p->main_wallet_id)->exists()) return 0;
                try { $wallets=MerchantFundingPolicy::wallets((int)$p->merchant_id,$p->network); }
                catch (RuntimeException) { return 0; }
                if (!MerchantFundingPolicy::identity($p,$wallets)) return 0;
                $this->insert($this->base($wallets[0],$wallets[1],$p->asset),['kind'=>'auto','policy_id'=>$p->id,'policy_revision'=>$p->revision,'state'=>'checking']);
                return 1;
            },3);
        }
        return $count;
    }

    public static function currentPolicy(object $r): ?object
    {
        if ($r->kind!=='auto') return null;
        $p=DB::table('merchant_funding_policies')->where('id',$r->policy_id)->where('automatic',true)->where('revision',$r->policy_revision)->first();
        return $p && (int)$p->merchant_id===(int)$r->merchant_id && (int)$p->main_wallet_id===(int)$r->main_wallet_id
            && (int)$p->payout_wallet_id===(int)$r->payout_wallet_id && $p->network===$r->network && $p->asset===$r->asset
            && $p->main_address===$r->main_address && $p->payout_address===$r->payout_address?$p:null;
    }

    public static function finish(object $r,string $state,array $extra=[]): void
    {
        DB::table('merchant_funding_requests')->where('id',$r->id)->update($extra+['state'=>$state,
            'active_wallet_id'=>in_array($state,['cancelled','not_needed','confirmed','failed'],true)?null:$r->main_wallet_id,'updated_at'=>now()]);
    }

    public function cancel(int $merchant,string $id,?int $actor=null): bool
    {
        return DB::transaction(function () use ($merchant,$id,$actor) {
            DB::table('merchants')->where('id',$merchant)->lockForUpdate()->first(['id']);
            MerchantFinanceAccess::assertLocked($actor,$merchant);
            $r=DB::table('merchant_funding_requests')->where('merchant_id',$merchant)->where('id',$id)->lockForUpdate()->first();
            if (!$r || !in_array($r->state,['checking','planned'],true) || DB::table('merchant_funding_transfers')->where('funding_request_id',$id)->exists()) return false;
            self::finish($r,'cancelled');
            return true;
        },3);
    }

    public function check(object $r): string
    {
        if (!MerchantFundingPolicy::enabled()) return 'retry';
        $before=DB::transaction(function () use ($r) {
            [$main,$payout]=MerchantFundingPolicy::wallets((int)$r->merchant_id,$r->network);
            $row=DB::table('merchant_funding_requests')->where('id',$r->id)->lockForUpdate()->first();
            if (!$row || $row->state!=='checking') return null;
            if (!MerchantFundingPolicy::identity($row,[$main,$payout])) { self::finish($row,'review'); return null; }
            if (!self::currentPolicy($row)) { self::finish($row,'cancelled'); return null; }
            MerchantPayoutReservations::guardWallet($payout);
            return MerchantFundingPolicy::fence($payout);
        },3);
        if ($before===null) return 'retry';
        $proof=MerchantFinalizedBalanceProvider::validate($this->balances->read($r->network,$r->payout_address),$r->network,$r->payout_address);
        return DB::transaction(function () use ($r,$before,$proof) {
            [$main,$payout]=MerchantFundingPolicy::wallets((int)$r->merchant_id,$r->network);
            $row=DB::table('merchant_funding_requests')->where('id',$r->id)->lockForUpdate()->first();
            if (!$row || $row->state!=='checking') return 'retry';
            if (!MerchantFundingPolicy::identity($row,[$main,$payout])) { self::finish($row,'review'); return 'review'; }
            if (!($p=self::currentPolicy($row))) { self::finish($row,'cancelled'); return 'done'; }
            MerchantPayoutReservations::guardWallet($payout);
            if (MerchantFundingPolicy::fence($payout)!==$before) return 'retry';
            $last=DB::table('merchant_funding_requests')->where('payout_wallet_id',$payout->id)->where('asset',$row->asset)
                ->where('state','confirmed')->max('finalized_block');
            if ($last!==null && $proof['block_number']<=(int)$last) return 'retry';
            $balance=$proof['balances'][$row->asset];
            if (OutgoingPreflight::sufficient($balance,$p->minimum_units)) { self::finish($row,'not_needed'); return 'done'; }
            $amount=ExactUnits::deficit($p->target_units,$balance);
            self::finish($row,'planned',['amount_units'=>$amount]);
            return 'retry';
        },3);
    }
}
