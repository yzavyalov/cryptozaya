<?php
namespace App\Http\Middleware;

use App\Services\Security\InternalHmac;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class VerifyWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $network = match ($request->path()) {
            'api/internal/tron-wallets', 'api/crypto/tron-webhook' => 'tron',
            'api/internal/eth-wallets', 'api/crypto/eth-webhook' => 'ethereum',
            default => null,
        };
        if ($network === null) return response()->json(['error' => 'Forbidden'], 403);
        $secret = config("services.$network.webhook_secret");
        if (!is_string($secret) || strlen($secret) < 64) return response()->json(['error' => 'Authentication unavailable'], 503);
        $signature = $request->header('X-Signature', '');
        $timestamp = $request->header('X-Timestamp', '');
        $nonce = $request->header('X-Nonce', '');
        if (!preg_match('/^[a-f0-9]{64}$/D', $signature) || !preg_match('/^[0-9]{10}$/D', $timestamp) || !preg_match('/^[a-f0-9]{32}$/D', $nonce) || abs(time() - (int) $timestamp) > 60) {
            return response()->json(['error' => 'Invalid authentication'], 401);
        }
        $expected = InternalHmac::signature($secret, $request->method(), $request->getRequestUri(), $timestamp, $nonce, $request->getContent());
        if (!hash_equals($expected, $signature)) return response()->json(['error' => 'Invalid authentication'], 401);
        try {
            $fresh = Cache::store('database')->add("internal-hmac:$network:$nonce", 1, 121);
        } catch (\Throwable) {
            return response()->json(['error' => 'Authentication unavailable'], 503);
        }
        if (!$fresh) return response()->json(['error' => 'Duplicate request'], 409);
        return $next($request);
    }
}
