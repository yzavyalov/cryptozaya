<?php

namespace App\Services\Operations\Balances;

use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\RecipientAddress;
use App\Services\Operations\Sweep\ExactUnits;
use App\Services\Operations\Sweep\MerchantSweepWallets;
use App\Services\Operations\TransferEvidence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Read-only reporting; never use these observations to authorize spending. */
final class MerchantBalanceReport
{
    private function blank(string $network,string $asset,int $decimals): array
    {
        return ['network'=>$network,'asset'=>$asset,'decimals'=>$decimals,
            'wallet_count'=>[1=>0,2=>0,3=>0],'fresh_count'=>[1=>0,2=>0,3=>0],'known_units'=>[1=>'0',2=>'0',3=>'0'],
            'fee_due_units'=>'0','fee_review_count'=>0,'payout_reserved_units'=>'0','gas_reserved_units'=>'0',
            'sweep_reserved_units'=>'0','outgoing_count'=>0,'outgoing_known_units'=>'0','outgoing_unknown_count'=>0,
            'payout_busy'=>false,'payout_identity_review'=>false];
    }

    private function add(array &$row,string $name,string $units): void
    {
        $row[$name]=ExactUnits::add($row[$name],OutgoingPreflight::integer($units));
    }

    private function fresh(object $wallet,?object $snapshot): bool
    {
        if (!$snapshot || (int)$snapshot->merchant_id!==(int)$wallet->merchant_id || $snapshot->network!==$wallet->network
            || $snapshot->address!==RecipientAddress::canonical($wallet->network,$wallet->number)
            || (int)$snapshot->wallet_role!==(int)$wallet->status) return false;
        $observed=Carbon::parse($snapshot->observed_at);
        return !$observed->gt(now()) && $observed->gt(now()->subSeconds(MerchantBalancePolicy::snapshotSeconds()));
    }

    public function report(int $merchantId): array
    {
        if (!DB::table('merchants')->where('id',$merchantId)->exists()) throw new \RuntimeException('Merchant unavailable.');
        $wallets=DB::table('merchant_wallets')->where('merchant_id',$merchantId)->whereIn('status',[1,2,3])
            ->whereIn('network',['tron','ethereum'])->orderBy('id')->get(['id','merchant_id','network','number','status']);
        $snapshots=DB::table('merchant_wallet_balance_snapshots')->where('merchant_id',$merchantId)->get()->keyBy(fn($r)=>$r->wallet_id.':'.$r->asset);
        $lastOutgoing=DB::table('outgoing_transfer_attempts as o')
            ->join('merchant_wallets as w',fn($j)=>$j->on('w.id','=','o.wallet_id')->where('o.wallet_type','merchant_wallet'))
            ->where('w.merchant_id',$merchantId)->groupBy('o.wallet_id')->selectRaw('o.wallet_id,MAX(o.updated_at) AS last_update')
            ->get()->keyBy('wallet_id');
        $rows=[]; $byId=$wallets->keyBy('id');
        foreach (['tron','ethereum'] as $network) foreach (MerchantBalancePolicy::assets($network) as $asset=>$decimals)
            $rows[$network.':'.$asset]=$this->blank($network,$asset,$decimals);
        foreach ($wallets as $wallet) {
            $role=(int)$wallet->status;
            // Do not count ambiguous addresses twice, including collisions with personal wallets.
            $unique=MerchantSweepWallets::uniqueAddress($wallet,false)!==null;
            foreach (MerchantBalancePolicy::assets($wallet->network) as $asset=>$decimals) {
                $k=$wallet->network.':'.$asset; $snapshot=$snapshots->get($wallet->id.':'.$asset);
                ++$rows[$k]['wallet_count'][$role];
                if (!$unique || !$this->fresh($wallet,$snapshot)) continue;
                $last=$lastOutgoing->get($wallet->id);
                if ($last && Carbon::parse($last->last_update)->gte(Carbon::parse($snapshot->observed_at))) continue;
                try { $units=OutgoingPreflight::integer($snapshot->balance_units); }
                catch (\RuntimeException) { continue; }
                ++$rows[$k]['fresh_count'][$role];
                $rows[$k]['known_units'][$role]=ExactUnits::add($rows[$k]['known_units'][$role],$units);
            }
        }
        foreach (DB::table('merchant_fee_accounts as a')->join('merchant_fee_entries as e','e.fee_account_id','=','a.id')
            ->where('a.merchant_id',$merchantId)->whereIn('e.state',['pending','reserved','review'])
            ->get(['a.main_wallet_id','a.network','a.asset','a.main_address','e.fee_units','e.state']) as $entry) {
            $k=$entry->network.':'.$entry->asset;
            if (!isset($rows[$k])) continue;
            $this->add($rows[$k],'fee_due_units',$entry->fee_units);
            if ($entry->state==='review') ++$rows[$k]['fee_review_count'];
            $wallet=$byId->get($entry->main_wallet_id);
            if (!$wallet || (int)$wallet->status!==3 || $wallet->network!==$entry->network
                || RecipientAddress::canonical($wallet->network,$wallet->number)!==$entry->main_address) {
                ++$rows[$k]['fee_review_count'];
                foreach (MerchantBalancePolicy::assets($entry->network) as $asset=>$d) $rows[$entry->network.':'.$asset]['payout_identity_review']=true;
            }
        }
        foreach (DB::table('merchant_payout_reservations')->where('merchant_id',$merchantId)->whereIn('state',['held','attached','review'])->get() as $hold) {
            $k=$hold->network.':'.$hold->asset; $native=$hold->network.':'.$hold->native_asset;
            if (!isset($rows[$k],$rows[$native])) continue;
            $this->add($rows[$k],'payout_reserved_units',$hold->amount_units);
            $this->add($rows[$native],'gas_reserved_units',$hold->network_fee_units);
            $wallet=$byId->get($hold->wallet_id);
            if ($hold->state==='review' || !$wallet || (int)$wallet->status!==2 || $wallet->network!==$hold->network
                || RecipientAddress::canonical($wallet->network,$wallet->number)!==$hold->sender) {
                foreach (MerchantBalancePolicy::assets($hold->network) as $asset=>$d) $rows[$hold->network.':'.$asset]['payout_identity_review']=true;
            }
        }
        foreach (DB::table('merchant_sweep_batches')->where('merchant_id',$merchantId)->whereNotNull('active_wallet_id')->get(['network','asset','principal_units']) as $sweep) {
            $k=$sweep->network.':'.$sweep->asset;
            if (isset($rows[$k])) $this->add($rows[$k],'sweep_reserved_units',$sweep->principal_units);
        }
        $funding=\Illuminate\Support\Facades\Schema::hasTable('merchant_funding_transfers');
        $outgoing=DB::table('outgoing_transfer_attempts as o')
            ->join('merchant_wallets as w',fn($j)=>$j->on('w.id','=','o.wallet_id')->where('o.wallet_type','merchant_wallet'))
            ->leftJoin('merchant_sweep_transfers as s','s.id','=','o.id')->leftJoin('merchant_fee_transfers as f','f.id','=','o.id')
            ->when($funding,fn($q)=>$q->leftJoin('merchant_funding_transfers as mt','mt.id','=','o.id'))
            ->where('w.merchant_id',$merchantId)->where(fn($q)=>$q->whereNotNull('o.active_sender')->orWhereNotIn('o.status',['confirmed','failed']))
            ->get(['w.status as role','w.network as wallet_network','o.network','o.asset','o.amount','s.amount_units as sweep_units','f.amount_units as fee_units',...($funding?['mt.amount_units as funding_units']:[])]);
        foreach ($outgoing as $out) {
            $k=$out->network.':'.$out->asset;
            if (isset($rows[$k])) {
                ++$rows[$k]['outgoing_count'];
                $units=$out->sweep_units??$out->fee_units??$out->funding_units??null;
                if ($units===null && (is_string($out->amount)||is_int($out->amount))) $units=TransferEvidence::units((string)$out->amount,$rows[$k]['decimals']);
                if ($units===null) ++$rows[$k]['outgoing_unknown_count'];
                else $this->add($rows[$k],'outgoing_known_units',$units);
            }
            if ((int)$out->role===2) foreach (MerchantBalancePolicy::assets($out->wallet_network) as $asset=>$d)
                $rows[$out->wallet_network.':'.$asset]['payout_busy']=true;
        }
        // A former main wallet must not be presented as freely spendable.
        foreach (DB::table('merchant_fee_accounts as a')->join('merchant_wallets as w','w.id','=','a.main_wallet_id')
            ->where('w.merchant_id',$merchantId)->where('w.status',2)->get(['w.network']) as $account)
            foreach (MerchantBalancePolicy::assets($account->network) as $asset=>$d) $rows[$account->network.':'.$asset]['payout_identity_review']=true;
        foreach ($rows as &$row) {
            $complete=true; $total='0';
            foreach ([1=>'deposit',2=>'payout',3=>'main'] as $role=>$label) {
                $known=$row['known_units'][$role]; $total=ExactUnits::add($total,$known);
                $ok=$row['wallet_count'][$role]===$row['fresh_count'][$role];
                if (!$ok) $complete=false;
                $row[$label.'_observed_units']=$ok?$known:null;
            }
            $row['known_total_units']=$total; $row['observed_total_units']=$complete?$total:null;
            $held=ExactUnits::add($row['payout_reserved_units'],$row['gas_reserved_units']);
            $row['payout_available_estimate_units']=null;
            $row['payout_deficit_units']=null;
            if ($row['wallet_count'][2]===1 && !$row['payout_busy'] && !$row['payout_identity_review'] && $row['payout_observed_units']!==null) {
                $row['payout_available_estimate_units']=ExactUnits::deficit($row['payout_observed_units'],$held);
                $row['payout_deficit_units']=ExactUnits::deficit($held,$row['payout_observed_units']);
            }
        }
        unset($row);
        return array_values($rows);
    }
}
