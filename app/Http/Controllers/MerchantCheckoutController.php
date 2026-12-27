<?php

namespace App\Http\Controllers;

use App\Services\Merchants\Payments\MerchantCheckout;
use Illuminate\Support\Str;

final class MerchantCheckoutController extends Controller
{
    private function headers(?string $nonce=null): array
    {
        return ['Cache-Control'=>'private, no-store, max-age=0','Pragma'=>'no-cache','Referrer-Policy'=>'no-referrer',
            'X-Content-Type-Options'=>'nosniff','X-Frame-Options'=>'DENY','X-Robots-Tag'=>'noindex, nofollow, noarchive',
            'Permissions-Policy'=>'camera=(), microphone=(), geolocation=()',
            'Content-Security-Policy'=>"default-src 'none'; img-src 'self' data:; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'"];
    }

    public function show(string $token)
    {
        try { $state=MerchantCheckout::read($token,true); }
        catch (\Throwable) {return response('Payment temporarily unavailable.',503,$this->headers());}
        if (!$state) return response('Payment link unavailable.',404,$this->headers());
        $nonce=Str::random(32);
        return response()->view('checkout.payment',compact('state','nonce'),200,$this->headers($nonce));
    }

    public function progress(string $token)
    {
        try { $state=MerchantCheckout::read($token,false); }
        catch (\Throwable) {return response()->json(['code'=>'UNAVAILABLE'],503,$this->headers());}
        return response()->json($state??['code'=>'NOT_FOUND'],$state?200:404,$this->headers());
    }
}
