<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DepositRequest;
use App\Http\Requests\Api\ExchangeRequest;
use App\Http\Requests\Api\WithdrawRequest;
use App\Services\Operations\MerchantDepositService;
use App\Services\Operations\MerchantWithdrawalService;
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
        $row=DB::table('outgoing_transfer_attempts')
            ->where('merchant_id',$request->attributes->get('merchant')->id)
            ->where('source','merchant_api')->where('id',$id)->first();
        if (!$row) return response()->json(['code'=>'NOT_FOUND'],404);
        return response()->json(['operation_id'=>$row->id,'status'=>$row->status,'txHash'=>$row->tx_hash]);
    }

    public function depositStatus(Request $request,string $id)
    {
        $merchantId=$request->attributes->get('merchant')->id;
        $row=DB::table('merchant_deposit_requests as r')
            ->join('merchant_transactions as t','t.id','=','r.merchant_transaction_id')
            ->join('currencies as c','c.id','=','t.currency_id')
            ->where('r.merchant_id',$merchantId)->where('t.merchant_id',$merchantId)
            ->where('t.type_transactions',1)->where('t.id',$id)
            ->select('t.id','t.merchant_system_transaction_id','t.merchant_system_user_id','t.network','c.name as currency','t.sum','t.wallet_to','t.status')->first();
        if (!$row) return response()->json(['code'=>'NOT_FOUND'],404);
        return response()->json([
            'operation_id'=>$row->id,'status'=>(int)$row->status,'address'=>$row->wallet_to,
            'transaction_id'=>$row->merchant_system_transaction_id,'user_id'=>(string)$row->merchant_system_user_id,
            'network'=>$row->network,'currency'=>$row->currency,'amount'=>(string)$row->sum,
        ]);
    }
}
