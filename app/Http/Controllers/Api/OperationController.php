<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DepositRequest;
use App\Http\Requests\Api\ExchangeRequest;
use App\Http\Requests\Api\WithdrawRequest;
use App\Services\Operations\MerchantDepositService;
use App\Services\Operations\MerchantDepositProgress;
use App\Services\Merchants\Payments\MerchantCheckout;
use App\Services\Merchants\MerchantApiAccess;
use App\Services\Operations\CurrencyService;
use App\Services\Operations\MerchantWithdrawalService;
use App\Services\Operations\Payouts\MerchantPayoutRequests;
use Illuminate\Support\Facades\Schema;
use App\Services\Tron\ExchangeTronCoinGekoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OperationController extends Controller
{
    public function deposit(DepositRequest $request, MerchantDepositService $service)
    {
        return $service->create($request->attributes->get('merchant'), $request->validated());
    }

    public function withdraw(WithdrawRequest $request, MerchantWithdrawalService $service)
    {
        return $service->withdraw($request->attributes->get('merchant'), $request->validated());
    }

    public function exchange(ExchangeRequest $request, ExchangeTronCoinGekoService $service)
    {
        $validated=$request->validated();
        return $service->getExchangeRate($validated['from'],$validated['to']);
    }

    public function withdrawalStatus(Request $request,string $id)
    {
        return DB::transaction(function () use ($request,$id) {
            $owner=MerchantApiAccess::locked($request->attributes->get('merchant'));
            if (!$owner) return response()->json(['code'=>'MERCHANT_INACTIVE'],403);
            $merchantId=$owner->id;
            if (Schema::hasTable('merchant_payout_requests')) {
                $queued=DB::table('merchant_payout_requests')->where('merchant_id',$merchantId)->where('id',$id)->first();
                if ($queued) return response()->json(MerchantPayoutRequests::response($queued));
            }
            $row=DB::table('outgoing_transfer_attempts')
                ->where('merchant_id',$merchantId)
                ->where('source','merchant_api')->where('id',$id)->first();
            if (!$row) return response()->json(['code'=>'NOT_FOUND'],404);
            return response()->json(['operation_id'=>$row->id,'status'=>$row->status,'txHash'=>$row->tx_hash]);
        },3);
    }

    public function depositStatus(Request $request,string $id)
    {
        try {
            return DB::transaction(function () use ($request, $id) {
                $owner=MerchantApiAccess::locked($request->attributes->get('merchant'));
                if (!$owner) return response()->json(['code'=>'MERCHANT_INACTIVE'],403);
                $merchantId=$owner->id;
                $row=DB::table('merchant_transactions')
                    ->where('merchant_id',$merchantId)->where('type_transactions',1)
                    ->where('id',$id)->lockForUpdate()->first();
                if (!$row) return response()->json(['code'=>'NOT_FOUND'],404);
                $deposit=DB::table('merchant_deposit_requests')->where('merchant_id',$merchantId)
                    ->where('merchant_transaction_id',$id)->first();
                if (!$deposit) return response()->json(['code'=>'NOT_FOUND'],404);
                $currency=DB::table('currencies')->where('id',$row->currency_id)->where('network',$row->network)->first();
                if (!$currency) return response()->json(['code'=>'DEPOSIT_STATUS_UNAVAILABLE'],503);
                $progress=MerchantDepositProgress::response(MerchantDepositProgress::units(
                    $row, CurrencyService::curencyForTronBlockchain($currency->name), $deposit->expires_at
                ));
                if (!in_array((int)$row->status,[1,2],true)
                    || ((int)$row->status===2)!==in_array($progress['payment_status'],['paid','overpaid'],true)) {
                    $progress['payment_status']='review_required';
                }
                try { $payment=MerchantCheckout::api($row,$deposit,$currency->name,$progress); }
                catch (\Throwable) { $payment=['payment'=>null,'payment_error'=>'PAYMENT_INSTRUCTIONS_UNAVAILABLE']; }
                return response()->json([
                    'operation_id'=>$row->id,'status'=>(int)$row->status,'address'=>$row->wallet_to,
                    'transaction_id'=>$row->merchant_system_transaction_id,'user_id'=>(string)$row->merchant_system_user_id,
                    'network'=>$row->network,'currency'=>$currency->name,'amount'=>(string)$row->sum,
                ]+$progress+$payment)->header('Cache-Control','private, no-store');
            },3);
        } catch (\Throwable) {return response()->json(['code'=>'DEPOSIT_STATUS_UNAVAILABLE'],503);}
    }
}
