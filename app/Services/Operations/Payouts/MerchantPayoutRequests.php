<?php
namespace App\Services\Operations\Payouts;

use App\Models\Merchant;
use App\Models\Merchanttransaction;
use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\CurrencyService;
use App\Services\Operations\MerchantCallbackOutbox;
use App\Services\Operations\TransferEvidence;
use App\Services\Operations\WalletBalanceSnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

final class MerchantPayoutRequests
{
    public static function amount(object $r): string
    {
        return WalletBalanceSnapshot::decimal($r->amount_units,MerchantBalancePolicy::assets($r->network)[$r->asset]);
    }

    public static function reservationKey(string $id): string { return 'merchant-payout:'.$id; }

    /** The API compatibility fingerprint is independent of the selected payout wallet. */
    public static function fingerprint(string $key,string $user,string $network,string $asset,string $to,string $amount): string
    {
        return hash('sha256',json_encode([$key,$user,$network,$asset,$to,bcadd($amount,'0',$asset==='ETH'?8:6)],JSON_THROW_ON_ERROR));
    }

    public static function response(object $r): array
    {
        $row=$r->reservation_id===null?null:DB::table('outgoing_transfer_attempts')->where('id',$r->id)->where('merchant_id',$r->merchant_id)
            ->where('source','merchant_payout')->first(['status','tx_hash']);
        $status=match($r->state) {
            'queued'=>'queued',
            'paying'=>match($row->status??null) {
                MerchantPayoutExecutor::UNKNOWN=>'unknown',
                MerchantPayoutExecutor::SUBMITTED=>'submitted',
                MerchantPayoutExecutor::SIGNED,MerchantPayoutExecutor::SIGNING=>'processing',
                default=>'review_required',
            },
            'confirmed'=>'confirmed','failed'=>'failed',default=>'review_required',
        };
        return ['operation_id'=>$r->id,'status'=>$status,'txHash'=>$r->broadcast_claimed_at!==null?($row->tx_hash??null):null,
            'reserved'=>$r->reservation_id!==null && in_array($r->state,['paying','review'],true),
            'failure_code'=>$r->failure_code];
    }

    public static function http(object $r): JsonResponse
    {
        $body=self::response($r);
        return response()->json($body,in_array($body['status'],['confirmed','failed'],true)?200:202);
    }

    /** Called under authenticated merchant row lock from the API; no external calls. */
    public function acceptLocked(Merchant $owner,array $data,string $network,string $asset,int $currencyId,string $amount,string $to,string $key,string $fp): JsonResponse
    {
        if (DB::transactionLevel()===0) throw new RuntimeException('Payout intake requires merchant transaction.');
        if (Schema::hasTable('merchant_payout_requests')) {
            $old=DB::table('merchant_payout_requests')->where('merchant_id',$owner->id)->where('request_key',$key)->first();
            if ($old) return hash_equals($old->request_hash,$fp)?self::http($old):response()->json(['code'=>'IDEMPOTENCY_CONFLICT'],409);
        }
        // Old journal keys remain readable and cannot be reused, even with all flags off.
        $old=DB::table('outgoing_transfer_attempts')->where('merchant_id',$owner->id)->where('merchant_request_key',$key)->where('source','merchant_api')->first();
        if ($old) {
            if (!hash_equals($old->request_hash,$fp)) return response()->json(['code'=>'IDEMPOTENCY_CONFLICT'],409);
            return response()->json(['status'=>$old->status,'operation_id'=>$old->id,'txHash'=>$old->tx_hash],in_array($old->status,['confirmed','failed'],true)?200:202);
        }
        if (Merchanttransaction::where('merchant_id',$owner->id)->where('type_transactions',2)->where('merchant_system_transaction_id',$data['transaction_id'])->exists())
            return response()->json(['code'=>'LEGACY_OPERATION_EXISTS'],409);
        if (!MerchantPayoutPolicy::enabled() || !Schema::hasTable('merchant_payout_requests'))
            return response()->json(['code'=>'PAYOUT_INTAKE_DISABLED'],503);
        $wallets=DB::table('merchant_wallets')->where('merchant_id',$owner->id)->where('network',$network)->where('status',2)->lockForUpdate()->get(['id']);
        if ($wallets->count()!==1) return response()->json(['code'=>'WALLET_UNAVAILABLE'],422);
        try { $w=MerchantPayoutPolicy::wallet((int)$owner->id,(int)$wallets->first()->id); }
        catch (RuntimeException) { return response()->json(['code'=>'WALLET_UNAVAILABLE'],422); }
        if ($w->address===$to || !DB::table('merchant_wallets')->where('id',$w->id)->whereNotNull('private_key')->where('private_key','<>','')->exists())
            return response()->json(['code'=>'WALLET_UNAVAILABLE'],422);
        $units=TransferEvidence::units($amount,MerchantBalancePolicy::assets($network)[$asset]);
        if ($units===null || $units==='0') return response()->json(['code'=>'INVALID_TRANSFER'],422);
        $id=(string)Str::uuid();
        $tx=Merchanttransaction::create(['merchant_id'=>$owner->id,'type_transactions'=>2,'status'=>6,'network'=>$network,'wallet_from'=>$w->address,
            'wallet_to'=>$to,'merchant_system_user_id'=>(string)$data['user_id'],'merchant_system_transaction_id'=>$data['transaction_id'],'sum'=>$amount,'currency_id'=>$currencyId]);
        DB::table('merchant_payout_requests')->insert(['id'=>$id,'merchant_id'=>$owner->id,'wallet_id'=>$w->id,'merchant_transaction_id'=>$tx->id,
            'network'=>$network,'asset'=>$asset,'sender'=>$w->address,'recipient'=>$to,'amount_units'=>$units,'currency_id'=>$currencyId,
            'external_transaction_id'=>$data['transaction_id'],'external_user_id'=>(string)$data['user_id'],
            'request_key'=>$key,'request_hash'=>$fp,'state'=>'queued','created_at'=>now(),'updated_at'=>now()]);
        return self::http(DB::table('merchant_payout_requests')->where('id',$id)->first());
    }

    /** Verify immutable external request and linked merchant transaction before any action. */
    public static function transaction(object $r): object
    {
        $tx=DB::table('merchant_transactions')->where('id',$r->merchant_transaction_id)->where('merchant_id',$r->merchant_id)->lockForUpdate()->first();
        $currency=DB::table('currencies')->where('id',$r->currency_id)->where('network',$r->network)->first();
        $amount=self::amount($r);
        $key=hash('sha256',json_encode([(int)$r->merchant_id,$r->external_transaction_id],JSON_THROW_ON_ERROR));
        if (!$tx || !$currency || (int)$tx->status!==6 || (int)$tx->type_transactions!==2 || $tx->network!==$r->network
            || $tx->wallet_from!==$r->sender || $tx->wallet_to!==$r->recipient || (int)$tx->currency_id!==(int)$r->currency_id
            || CurrencyService::curencyForTronBlockchain($currency->name)!==$r->asset
            || (string)$tx->merchant_system_transaction_id!==$r->external_transaction_id || (string)$tx->merchant_system_user_id!==$r->external_user_id
            || (!is_string($tx->sum) && !is_int($tx->sum)) || TransferEvidence::units((string)$tx->sum,MerchantBalancePolicy::assets($r->network)[$r->asset])!==$r->amount_units
            || !hash_equals($r->request_key,$key) || !hash_equals($r->request_hash,self::fingerprint($key,$r->external_user_id,$r->network,$r->asset,$r->recipient,$amount)))
            throw new RuntimeException('Payout transaction identity mismatch.');
        return $tx;
    }

    /** Caller holds request and transaction locks. Callback is written atomically, never sent here. */
    public static function finish(object $r,object $tx,string $state,?string $hash,?string $code=null,?string $fee=null): void
    {
        if (!in_array($state,['confirmed','failed'],true)) throw new RuntimeException('Invalid payout terminal state.');
        $changed=DB::table('merchant_transactions')->where('id',$tx->id)->where('status',6)->update(['status'=>$state==='confirmed'?2:3,'updated_at'=>now()]);
        if ($changed!==1) throw new RuntimeException('Payout transaction settlement conflict.');
        DB::table('merchant_payout_requests')->where('id',$r->id)->update(['state'=>$state,'failure_code'=>$code,'signed_payload'=>null,'finalized_at'=>now(),'updated_at'=>now()]);
        app(MerchantCallbackOutbox::class)->enqueue($tx,'withdraw.'.$state,$hash??'',self::amount($r),$r->asset,0,
            ['operation_id'=>$r->id,'failure_code'=>$code,'network_fee_units'=>$fee]);
    }
}
