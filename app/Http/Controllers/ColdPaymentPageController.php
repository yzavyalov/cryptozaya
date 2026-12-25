<?php

namespace App\Http\Controllers;

use App\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class ColdPaymentPageController extends Controller
{
    public function show(Request $request,int $walletId): Response
    {
        abort_unless(app()->environment('local'),404);
        $userId=Auth::id();
        abort_unless($userId && (int)$request->session()->get('security_verified_user_id')===(int)$userId,403);

        $wallet=Wallet::query()->whereKey($walletId)->where('user_id',$userId)
            ->where('storage_type','cold')->whereNull('privateKey')
            ->where(fn($q)=>$q->whereNull('is_hidden')->orWhere('is_hidden',false))
            ->select(['id','network','number','label'])->firstOrFail();
        abort_unless(in_array($wallet->network,['ethereum','tron'],true),404);

        $csp=implode('; ',[
            "default-src 'none'",
            "script-src 'self' 'wasm-unsafe-eval'",
            "style-src 'self' 'unsafe-inline'",
            "connect-src 'self'",
            "img-src 'self' data:",
            "font-src 'self'",
            "object-src 'none'",
            "base-uri 'none'",
            "frame-ancestors 'none'",
            "form-action 'none'",
        ]);

        return response()->view('cabinet.cold-wallet.send',[
            'wallet'=>$wallet,
            'paymentEnabled'=>config('cold_payment.enabled')===true,
            'broadcastEnabled'=>config('cold_payment.enabled')===true && config('cold_payment.broadcast_enabled')===true,
        ])->header('Content-Security-Policy',$csp)
            ->header('Cache-Control','no-store, private')
            ->header('Referrer-Policy','no-referrer')
            ->header('X-Content-Type-Options','nosniff')
            ->header('X-Frame-Options','DENY')
            ->header('Permissions-Policy','camera=(), microphone=(), geolocation=()');
    }
}
