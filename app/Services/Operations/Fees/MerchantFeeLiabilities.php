<?php

namespace App\Services\Operations\Fees;

use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\Sweep\ExactUnits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Preserve accrued fees even if the processing feature flags are later disabled. */
final class MerchantFeeLiabilities
{
    public static function applies(object $wallet): bool
    {
        if ((int)$wallet->status===3 && config('merchant_processing.fee_accrual')===true) return true;
        return Schema::hasTable('merchant_fee_accounts') && DB::table('merchant_fee_accounts')
            ->where('main_wallet_id',$wallet->id)->exists();
    }

    /** Legacy sender has no signed fee cap: do not spend a main wallet with unpaid fees. */
    public static function guardLegacy(object $wallet,string $asset,string $recipient,string $amount): void
    {
        if (!self::applies($wallet)) return;
        $quote=app(OutgoingPreflight::class)->quote($wallet->network,$asset,$wallet->number,$recipient,$amount);
        DB::transaction(function () use ($wallet,$asset,$quote) {
            $current=DB::table('merchant_wallets')->where('id',$wallet->id)->lockForUpdate()->first();
            if (!$current || (int)$current->status!==3 || $current->network!==$wallet->network || $current->number!==$wallet->number
                || (int)$current->merchant_id!==(int)$wallet->merchant_id) throw new RuntimeException('Main wallet identity changed.');
            self::assertFunds($current,$asset,$quote);
            if (DB::table('merchant_fee_accounts as a')->join('merchant_fee_entries as e','e.fee_account_id','=','a.id')
                ->where('a.main_wallet_id',$current->id)->whereIn('e.state',['pending','reserved','review'])->exists())
                throw new RuntimeException('Settle service fees before legacy main wallet transfer.');
        },3);
    }

    /** Caller holds the main wallet row lock. Quote must be fresh. */
    public static function assertFunds(object $wallet,string $asset,array $quote,bool $settlement=false): void
    {
        if (!self::applies($wallet) && !$settlement) return;
        if ((int)$wallet->status!==3 || !Schema::hasTable('merchant_fee_entries')) throw new RuntimeException('Fee accounting unavailable.');
        $network=$wallet->network;
        $native=$network==='ethereum'?'ETH':'TRX';
        $address=\App\Services\Operations\RecipientAddress::canonical($network,$wallet->number);
        if (!$address || ($quote['asset']??null)!==$asset || ($quote['native']??null)!==$native) throw new RuntimeException('Invalid fee reserve quote.');
        if (config('merchant_processing.fee_accrual')===true) {
            $eventFloor=MerchantFeePolicy::eventFloor(); $creditFloor=MerchantFeePolicy::creditFloor();
            if (!$eventFloor || !$creditFloor) throw new RuntimeException('Fee accounting boundaries missing.');
            $cast=DB::connection()->getDriverName()==='sqlite'?'TEXT':'CHAR';
            $events=DB::table('incoming_transfer_events as e')->where('e.network',$network)
                ->whereRaw($network==='ethereum'?'LOWER(e.recipient) = ?':'HEX(e.recipient) = HEX(?)',[$address])
                ->where('e.id','>=',$eventFloor)->whereIn('e.status',['observed','verified'])
                ->whereIn('e.asset',array_unique([$asset,$native]))
                ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('merchant_fee_entries as f')
                    ->where('f.source_type','main_event')->whereRaw("f.source_id = CAST(e.id AS $cast)"));
            $sweeps=DB::table('merchant_sweep_batches as b')->where('b.main_wallet_id',$wallet->id)
                ->whereIn('b.asset',array_unique([$asset,$native]))->where('b.state','collected')
                ->whereExists(fn($q)=>$q->selectRaw('1')->from('merchant_sweep_receipts as r')
                    ->whereColumn('r.sweep_batch_id','b.id')->where('r.incoming_transfer_credit_id','>=',$creditFloor))
                ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('merchant_fee_entries as f')
                    ->where('f.source_type','sweep_batch')->whereColumn('f.source_id','b.id'));
            if ($events->exists() || $sweeps->exists()) throw new RuntimeException('Unclassified merchant receipts.');
        }
        $totals=[];
        foreach (DB::table('merchant_fee_accounts as a')->join('merchant_fee_entries as e','e.fee_account_id','=','a.id')
            ->where('a.main_wallet_id',$wallet->id)->whereIn('a.asset',array_unique([$asset,$native]))
            ->whereIn('e.state',['pending','reserved','review'])
            ->get(['a.merchant_id','a.network','a.main_address','a.asset','e.fee_units','e.state']) as $row) {
            if ((int)$row->merchant_id!==(int)$wallet->merchant_id || $row->network!==$network || $row->main_address!==$address
                || $row->state==='review') throw new RuntimeException('Fee reserve requires review.');
            $totals[$row->asset]=ExactUnits::add($totals[$row->asset]??'0',OutgoingPreflight::integer($row->fee_units));
        }
        $amount=OutgoingPreflight::integer($quote['amount_units']??null);
        $fee=OutgoingPreflight::integer($quote['fee_units']??null);
        $assetReserve=$totals[$asset]??'0'; $nativeReserve=$totals[$native]??'0';
        if ($settlement && !OutgoingPreflight::sufficient($assetReserve,$amount)) throw new RuntimeException('Fee reservation missing.');
        $assetRequired=$settlement?$assetReserve:ExactUnits::add($assetReserve,$amount);
        $nativeRequired=ExactUnits::add($nativeReserve,$fee);
        if ($asset===$native && !$settlement) $nativeRequired=ExactUnits::add($nativeRequired,$amount);
        OutgoingPreflight::checkFunds($amount,$quote['asset_units'],$quote['native_units'],$fee,$asset===$native);
        if (!OutgoingPreflight::sufficient($quote['asset_units'],$assetRequired)
            || !OutgoingPreflight::sufficient($quote['native_units'],$nativeRequired)) throw new RuntimeException('Merchant fee reserve insufficient.');
    }
}
