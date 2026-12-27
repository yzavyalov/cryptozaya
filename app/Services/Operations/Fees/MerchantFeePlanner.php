<?php

namespace App\Services\Operations\Fees;

use App\Services\Operations\Sweep\ExactUnits;
use App\Services\Operations\Sweep\MerchantSweepWallets;
use App\Services\Operations\TransferForm;
use App\Services\Operations\WalletBalanceSnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Groups accrued commissions, but does not reserve blockchain funds or send. */
final class MerchantFeePlanner
{
    public function plan(int $id): string
    {
        if (!MerchantFeePolicy::planningEnabled()) return 'retry';
        $seed=DB::table('merchant_fee_entries')->where('id',$id)->first();
        if (!$seed) return 'review';
        if ($seed->state==='reserved') return $seed->fee_batch_id!==null?'done':'review';
        if (in_array($seed->state,['zero','excluded'],true)) return $seed->fee_batch_id===null?'done':'review';
        if ($seed->state!=='pending') return 'review';
        return DB::transaction(function () use ($seed,$id) {
            $account=DB::table('merchant_fee_accounts')->where('id',$seed->fee_account_id)->first();
            if (!$account || !MerchantFeePolicy::supported($account->network,$account->asset,(int)$account->decimals)) return 'review';
            $wallet=MerchantFeePolicy::mainWallet((int)$account->merchant_id,(int)$account->main_wallet_id,$account->network,$account->main_address);
            if (!$wallet) return 'review';
            $account=DB::table('merchant_fee_accounts')->where('id',$account->id)->lockForUpdate()->first();
            if (!$account || (int)$account->merchant_id!==(int)$wallet->merchant_id || $account->network!==$wallet->network
                || (int)$account->main_wallet_id!==(int)$wallet->id || MerchantSweepWallets::uniqueAddress($wallet)!==$account->main_address) return 'review';
            $entry=DB::table('merchant_fee_entries')->where('id',$id)->lockForUpdate()->first();
            if (!$entry || (int)$entry->fee_account_id!==(int)$account->id) return 'review';
            if ($entry->state==='reserved' && $entry->fee_batch_id!==null) return 'done';
            if ($entry->state!=='pending' || $entry->fee_batch_id!==null || !in_array($entry->classification,['sweep','external'],true)) return 'review';
            $destination=MerchantFeePolicy::serviceAddress($account->network);
            if ($destination===null) return 'retry';
            if ($destination===$account->main_address || MerchantSweepWallets::addressQuery('merchant_wallets',$account->network,$destination)->lockForUpdate()->first(['id'])) return 'review';

            $direct=$entry->classification==='external';
            $rows=$direct?collect([$entry]):DB::table('merchant_fee_entries')->where('fee_account_id',$account->id)
                ->where('classification','sweep')->where('state','pending')->whereNull('fee_batch_id')
                ->orderBy('id')->limit(500)->lockForUpdate()->get();
            if ($rows->isEmpty()) return 'retry';
            $count=max(1,min(500,(int)config('merchant_processing.fee_batch_min_entries',10)));
            $wait=max(1,min(1440,(int)config('merchant_processing.fee_batch_max_wait_minutes',15)));
            if (!$direct && $rows->count()<$count && Carbon::parse($rows->first()->created_at)->gt(now()->subMinutes($wait))) return 'retry';

            $total='0'; $ids=[];
            foreach ($rows as $item) {
                if ($item->state!=='pending' || $item->fee_batch_id!==null || (int)$item->rate_bps!==MerchantFeeMath::RATE_BPS
                    || $item->classification!==$entry->classification
                    || $item->source_type!==($direct?'main_event':'sweep_batch')
                    || !preg_match('/^[1-9][0-9]{0,77}$/D',$item->base_units)
                    || !preg_match('/^[1-9][0-9]{0,77}$/D',$item->fee_units)) return 'review';
                $math=MerchantFeeMath::calculate($item->base_units,$direct?0:(int)$item->carry_before);
                if ($math['fee_units']!==$item->fee_units || (!$direct && $math['remainder']!==(int)$item->carry_after)
                    || ($direct && ((int)$item->carry_before!==0 || (int)$item->carry_after!==0))) return 'review';
                $candidate=ExactUnits::add($total,$item->fee_units);
                try {
                    TransferForm::validate($account->network,$account->asset,
                        WalletBalanceSnapshot::decimal($candidate,(int)$account->decimals),$destination);
                } catch (InvalidArgumentException) {
                    // Preserve oversized entries for operator review; split otherwise valid sums.
                    if (!$ids) return 'review';
                    break;
                }
                $total=$candidate; $ids[]=(int)$item->id;
            }
            $batch=(string)Str::uuid();
            DB::table('merchant_fee_batches')->insert([
                'id'=>$batch,'fee_account_id'=>$account->id,'merchant_id'=>$account->merchant_id,
                'main_wallet_id'=>$account->main_wallet_id,'network'=>$account->network,'asset'=>$account->asset,
                'decimals'=>$account->decimals,'main_address'=>$account->main_address,'service_address'=>$destination,
                'kind'=>$direct?'external':'sweep','fee_units'=>$total,'entry_count'=>count($ids),'state'=>'planned',
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            $changed=DB::table('merchant_fee_entries')->whereIn('id',$ids)->where('state','pending')->whereNull('fee_batch_id')
                ->update(['state'=>'reserved','fee_batch_id'=>$batch,'updated_at'=>now()]);
            if ($changed!==count($ids)) throw new \RuntimeException('Fee reservation conflict.');
            return in_array($id,$ids,true)?'done':'retry';
        },3);
    }
}
