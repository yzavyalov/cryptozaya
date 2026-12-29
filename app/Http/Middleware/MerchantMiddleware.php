<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Models\Merchant;

class MerchantMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */

    public function handle(Request $request, Closure $next): Response
    {
        $header = $request->header('Authorization');

        if (!is_string($header) || count($request->headers->all('authorization'))!==1 || !str_starts_with($header, 'Bearer ')) {
            return response()->json(['error' => 'Unauthorized: token missing'], 401);
        }

        $token = substr($header, 7);
        if ($token==='' || strlen($token)>1024 || preg_match('/[^\x21-\x7e]/D',$token)) {
            return response()->json(['error'=>'Unauthorized: invalid token'],401);
        }
        $hashedToken = hash('sha256', $token);

        $matches = Merchant::whereNotNull('token')->where('token', $hashedToken)->limit(2)->get();
        $merchant = $matches->first();

        // Never select the first tenant when a credential is assigned to multiple merchants.
        // Also compare the digest exactly, independent of the database collation.
        if ($matches->count()!==1 || !is_string($merchant->token) || !hash_equals($merchant->token,$hashedToken)) {
            return response()->json(['error' => 'Unauthorized: invalid token'], 401);
        }

        $test = $request->is('api/sandbox/*', 'api/check', 'api/check/*');
        if (!in_array((int)$merchant->status, $test ? [1,2] : [2], true)) {
            return response()->json(['code'=>'MERCHANT_INACTIVE'],403);
        }
        $request->attributes->set('merchant', $merchant);

        $response=$next($request);
        $response->headers->set('Cache-Control','private, no-store');
        return $response;
    }

}
