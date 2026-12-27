<?php

namespace App\Services\Operations\Balances;

use App\Services\Operations\Fees\MerchantFeeLiabilities;
use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\Payouts\MerchantPayoutInsufficientFunds;
use App\Services\Operations\RecipientAddress;
use App\Services\Operations\Sweep\ExactUnits;
use App\Services\Operations\Sweep\MerchantSweepQuoteProvider;
use App\Services\Operations\TransferEvidence;
use App\Services\Operations\TransferForm;
use App\Services\Operations\WalletBalanceSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Durable, internal payout holds. No API entry point or broadcast in 05A.
 * MerchantLedgerPayoutSettlement supplies the future journal attachment and terminal settlement contract.
 * This class never signs or broadcasts.
 */
final class MerchantPayoutReservations
{
    public function __construct(private MerchantSweepQuoteProvider $quotes) {}

    /** Caller holds the wallet row lock. Existing legacy/sweep/fee senders cannot bypass a hold. */
    public static function guardWallet(object $wallet): void
    {
        if (!Schema::hasTable('merchant_payout_reservations')) {
            if (config('merchant_processing.payout_reservations')===true) throw new RuntimeException('Reservation storage unavailable.');
            return;
        }
        $address=RecipientAddress::canonical($wallet->network,$wallet->number);
        if (DB::table('merchant_payout_reservations')->whereIn('state',['held','attached','review'])->where(function ($q) use ($wallet,$address) {
            $q->where('wallet_id',$wallet->id);
            if ($address!==null) $q->orWhere(fn($q)=>$q->where('network',$wallet->network)
                ->whereRaw($wallet->network==='ethereum'?'LOWER(sender) = ?':'HEX(sender) = HEX(?)',[$address]));
        })->lockForUpdate()->first(['id'])) throw new RuntimeException('Wallet has a reserved payout.');
    }

    /** Active/ambiguous operations are not spendable. Count journal rows as a fence across the RPC read. */
    private function fence(object $wallet): int
    {
        $base=DB::table('outgoing_transfer_attempts')->where(function ($q) use ($wallet) {
            $q->where(fn($q)=>$q->where('wallet_type','merchant_wallet')->where('wallet_id',$wallet->id))
                ->orWhere(fn($q)=>$q->where('network',$wallet->network)
                    ->whereRaw($wallet->network==='ethereum'?'LOWER(sender) = ?':'HEX(sender) = HEX(?)',[$wallet->address]));
        });
        if ((clone $base)->where(function ($q) {
            $q->whereNotNull('active_sender')->orWhereNotIn('status',['confirmed','failed']);
        })->lockForUpdate()->first(['id'])) throw new RuntimeException('Sender has unresolved outgoing transfer.');
        return $base->count();
    }

    private function payoutWallet(int $merchantId,int $walletId): object
    {
        $wallet=MerchantBalancePolicy::wallet($merchantId,$walletId);
        if (!$wallet || (int)$wallet->status!==2 || MerchantFeeLiabilities::applies($wallet)) throw new RuntimeException('Payout wallet unavailable.');
        return $wallet;
    }

    /** Totals include token/native principal and gas in its native asset separately. */
    public static function totals(object $wallet): array
    {
        $principal=[]; $gas=[];
        $address=RecipientAddress::canonical($wallet->network,$wallet->number);
        $native=MerchantBalancePolicy::native($wallet->network);
        foreach (DB::table('merchant_payout_reservations')->where('wallet_id',$wallet->id)->whereIn('state',['held','attached','review'])->lockForUpdate()->get() as $row) {
            if ((int)$row->merchant_id!==(int)$wallet->merchant_id || $row->network!==$wallet->network || $row->sender!==$address
                || $row->native_asset!==$native || !isset(MerchantBalancePolicy::assets($wallet->network)[$row->asset])
                || (int)$wallet->status!==2) throw new RuntimeException('Payout reservation identity changed.');
            $amount=OutgoingPreflight::integer($row->amount_units);
            $fee=OutgoingPreflight::integer($row->network_fee_units);
            if ($amount==='0' || $fee==='0') throw new RuntimeException('Invalid payout reservation.');
            $principal[$row->asset]=ExactUnits::add($principal[$row->asset]??'0',$amount);
            $gas[$native]=ExactUnits::add($gas[$native]??'0',$fee);
        }
        return ['principal'=>$principal,'gas'=>$gas];
    }

    private function existing(int $merchantId,string $key,string $fingerprint): ?object
    {
        $row=DB::table('merchant_payout_reservations')->where('merchant_id',$merchantId)->where('request_key',$key)->lockForUpdate()->first();
        if ($row && !hash_equals($row->request_hash,$fingerprint)) throw new RuntimeException('Payout reservation identity conflict.');
        return $row;
    }

    private function intent(object $wallet,string $asset,string $amount,string $recipient): array
    {
        $recipient=RecipientAddress::canonical($wallet->network,$recipient);
        if ($recipient===null || $recipient===$wallet->address) throw new RuntimeException('Invalid payout recipient.');
        TransferForm::validate($wallet->network,$asset,$amount,$recipient);
        $units=TransferEvidence::units($amount,MerchantBalancePolicy::assets($wallet->network)[$asset]);
        return ['merchant_id'=>(int)$wallet->merchant_id,'wallet_id'=>(int)$wallet->id,'network'=>$wallet->network,'sender'=>$wallet->address,
            'recipient'=>$recipient,'asset'=>$asset,'amount_units'=>$units,'native_asset'=>MerchantBalancePolicy::native($wallet->network)];
    }

    /**
     * Two short SQL transactions around a read-only RPC. The second serializes
     * competing requests and rechecks the sender journal fence and all holds.
     */
    public function reserve(int $merchantId,int $walletId,string $requestId,string $asset,string $amount,string $recipient,?callable $onReserved=null): object
    {
        if (!MerchantBalancePolicy::reservationEnabled() || DB::transactionLevel()!==0) throw new RuntimeException('Payout reservations disabled or invalid context.');
        if ($requestId==='' || strlen($requestId)>255) throw new RuntimeException('Invalid payout request identity.');
        $key=hash('sha256',$requestId);
        $first=DB::transaction(function () use ($merchantId,$walletId,$key,$asset,$amount,$recipient,$onReserved) {
            $wallet=$this->payoutWallet($merchantId,$walletId);
            $intent=$this->intent($wallet,$asset,$amount,$recipient);
            $fingerprint=hash('sha256',json_encode($intent,JSON_THROW_ON_ERROR));
            if ($existing=$this->existing($merchantId,$key,$fingerprint)) {
                if ($onReserved!==null) $onReserved($existing,$wallet);
                return ['existing'=>$existing];
            }
            return ['intent'=>$intent,'fingerprint'=>$fingerprint,'fence'=>$this->fence($wallet)];
        },3);
        if (isset($first['existing'])) return $first['existing'];
        $intent=$first['intent']; $started=now();
        $decimal=WalletBalanceSnapshot::decimal($intent['amount_units'],MerchantBalancePolicy::assets($intent['network'])[$asset]);
        $quote=$this->quotes->quote($intent['network'],$asset,$intent['sender'],$intent['recipient'],$decimal);
        if (($quote['asset']??null)!==$asset || ($quote['native']??null)!==$intent['native_asset']
            || OutgoingPreflight::integer($quote['amount_units']??null)!==$intent['amount_units']) throw new RuntimeException('Payout quote mismatch.');
        $fee=OutgoingPreflight::integer($quote['fee_units']??null);
        $assetBalance=OutgoingPreflight::integer($quote['asset_units']??null);
        $nativeBalance=OutgoingPreflight::integer($quote['native_units']??null);
        if ($asset===$intent['native_asset'] && $assetBalance!==$nativeBalance) throw new RuntimeException('Native balance evidence inconsistent.');
        try { OutgoingPreflight::checkFunds($intent['amount_units'],$assetBalance,$nativeBalance,$fee,$asset===$intent['native_asset']); }
        catch (RuntimeException $e) {
            if ($e->getMessage()==='Insufficient funds for amount or network fee.') throw new MerchantPayoutInsufficientFunds($e->getMessage());
            throw $e;
        }
        return DB::transaction(function () use ($merchantId,$walletId,$key,$first,$intent,$started,$fee,$assetBalance,$nativeBalance,$onReserved) {
            if (!MerchantBalancePolicy::reservationEnabled()) throw new RuntimeException('Reservations disabled.');
            $wallet=$this->payoutWallet($merchantId,$walletId);
            if ($wallet->network!==$intent['network'] || $wallet->address!==$intent['sender']) throw new RuntimeException('Payout wallet changed.');
            if ($existing=$this->existing($merchantId,$key,$first['fingerprint'])) {
                if ($onReserved!==null) $onReserved($existing,$wallet);
                return $existing;
            }
            if ($started->lt(now()->subSeconds(30)) || $this->fence($wallet)!==$first['fence']) throw new RuntimeException('Payout quote expired or sender changed.');
            $totals=self::totals($wallet);
            $asset=$intent['asset']; $native=$intent['native_asset'];
            $assetRequired=ExactUnits::add($totals['principal'][$asset]??'0',$intent['amount_units']);
            $nativeRequired=ExactUnits::add(ExactUnits::add($totals['principal'][$native]??'0',$totals['gas'][$native]??'0'),$fee);
            if ($asset===$native) $nativeRequired=ExactUnits::add($nativeRequired,$intent['amount_units']);
            if (!OutgoingPreflight::sufficient($assetBalance,$assetRequired) || !OutgoingPreflight::sufficient($nativeBalance,$nativeRequired))
                throw new MerchantPayoutInsufficientFunds('Insufficient unreserved payout balance.');
            $id=(string)Str::uuid();
            DB::table('merchant_payout_reservations')->insert($intent+[
                'id'=>$id,'network_fee_units'=>$fee,'request_key'=>$key,'request_hash'=>$first['fingerprint'],'state'=>'held',
                'quote_started_at'=>$started,'created_at'=>now(),'updated_at'=>now(),
            ]);
            $hold=DB::table('merchant_payout_reservations')->where('id',$id)->first();
            if ($onReserved!==null) $onReserved($hold,$wallet);
            return $hold;
        },3);
    }

    /** Only unconsumed holds can be cancelled. No timeout/automatic release. */
    public function cancel(int $merchantId,string $id): bool
    {
        $seed=DB::table('merchant_payout_reservations')->where('merchant_id',$merchantId)->where('id',$id)->first();
        if (!$seed) return false;
        return DB::transaction(function () use ($seed,$merchantId,$id) {
            $wallet=$this->payoutWallet($merchantId,(int)$seed->wallet_id);
            $row=DB::table('merchant_payout_reservations')->where('merchant_id',$merchantId)->where('id',$id)->lockForUpdate()->first();
            if (!$row || $row->sender!==$wallet->address || $row->network!==$wallet->network || (int)$row->wallet_id!==(int)$wallet->id) return false;
            if ($row->state==='cancelled') return true;
            if ($row->state!=='held') return false;
            $this->fence($wallet);
            return DB::table('merchant_payout_reservations')->where('id',$id)->where('state','held')
                ->update(['state'=>'cancelled','cancelled_at'=>now(),'updated_at'=>now()])===1;
        },3);
    }
}
