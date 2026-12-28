<?php

namespace App\Http\Controllers;

use App\Services\Merchants\Payments\MerchantSandboxCheckout;
use Illuminate\Support\Str;

final class MerchantSandboxCheckoutController extends Controller
{
    private function headers(?string $nonce=null): array
    {
        return ['Cache-Control'=>'private, no-store, max-age=0','Referrer-Policy'=>'no-referrer',
            'X-Content-Type-Options'=>'nosniff','X-Frame-Options'=>'DENY','X-Robots-Tag'=>'noindex, nofollow, noarchive',
            'Content-Security-Policy'=>"default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'"];
    }

    public function show(string $id,string $token)
    {
        try {$state=MerchantSandboxCheckout::read($id,$token);}
        catch (\Throwable) {return response('Test checkout unavailable.',503,$this->headers());}
        if (!$state) return response('Test checkout not found.',404,$this->headers());
        $nonce=Str::random(32);
        return response()->view('checkout.sandbox',compact('state','nonce'),200,$this->headers($nonce));
    }

    public function progress(string $id,string $token)
    {
        try {$state=MerchantSandboxCheckout::read($id,$token);}
        catch (\Throwable) {return response()->json(['code'=>'UNAVAILABLE'],503,$this->headers());}
        return response()->json($state??['code'=>'NOT_FOUND'],$state?200:404,$this->headers());
    }
}
