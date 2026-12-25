<?php

namespace App\Http\Controllers;

use App\Services\ColdWallet\RegistrationChallenge;
use App\Services\ColdWallet\ColdWalletRegistration;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Response;
use Throwable;

class ColdWalletController extends Controller
{
    private function verifiedUserId(Request $request): int
    {
        abort_unless(
            config('cold_wallet.registration_enabled') === true,
            404
        );

        abort_unless(
            $request->isSecure() ||
            (
                app()->environment('local') &&
                in_array($request->getHost(), [
                    'localhost', '127.0.0.1', '::1', '[::1]'
                ], true)
            ),
            403
        );

        $userId = Auth::id();

        abort_unless(
            $userId &&
            (int) $request->session()->get(
                'security_verified_user_id'
            ) === (int) $userId,
            403
        );

        return (int) $userId;
    }

    public function index(Request $request): Response
    {
        $this->verifiedUserId($request);

        abort_if(
            is_file(public_path('hot')) ||
            !is_file(public_path('build/manifest.json')),
            503,
            'Cold wallet requires compiled frontend assets.'
        );

        $csp = implode('; ', [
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

        return response()
            ->view('cabinet.cold-wallet.index')
            ->header('Content-Security-Policy', $csp)
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Frame-Options', 'DENY');
    }

    public function challenge(
        Request $request,
        RegistrationChallenge $service
    ): JsonResponse {
        $userId = $this->verifiedUserId($request);

        $data = $request->validate([
            'network' => [
                'required',
                'string',
                'in:ethereum,tron',
            ],
            'address' => [
                'required',
                'string',
                'max:128',
            ],
        ]);

        if (array_diff(
            array_keys($request->all()),
            ['network', 'address']
        )) {
            return response()->json([
                'message' => 'Unexpected request fields.',
            ], 422);
        }

        try {
            $challenge = $service->issue(
                $userId,
                $request->session()->getId(),
                $data['network'],
                $data['address']
            );

            return response()
                ->json($challenge)
                ->header('Cache-Control', 'no-store');

        } catch (Throwable $e) {
            Log::warning(
                'Cold wallet challenge rejected.',
                [
                    'user_id' => $userId,
                    'exception' => get_class($e),
                ]
            );

            return response()->json([
                'message' => 'Unable to create registration challenge.',
            ], 422);
        }
    }

    public function register(
        Request $request,
        ColdWalletRegistration $service
    ): JsonResponse {
        $userId = $this->verifiedUserId($request);

        $data = $request->validate([
            'challenge_id' => [
                'required',
                'uuid',
            ],
            'signature' => [
                'required',
                'string',
                'regex:/^0x[0-9a-fA-F]{130}$/D',
            ],
            'label' => [
                'nullable',
                'string',
                'max:255',
            ],
        ]);

        if (array_diff(
            array_keys($request->all()),
            ['challenge_id', 'signature', 'label']
        )) {
            return response()->json([
                'message' => 'Unexpected request fields.',
            ], 422);
        }

        try {
            $wallet = $service->register(
                $userId,
                $request->session()->getId(),
                $data['challenge_id'],
                $data['signature'],
                $data['label'] ?? ''
            );

            return response()->json([
                'success' => true,
                'wallet' => [
                    'id' => $wallet->id,
                    'network' => $wallet->network,
                    'address' => $wallet->number,
                    'label' => $wallet->label,
                    'storage_type' => $wallet->storage_type,
                ],
            ], 201)->header(
                'Cache-Control',
                'no-store'
            );

        } catch (Throwable $e) {
            Log::warning(
                'Cold wallet registration rejected.',
                [
                    'user_id' => $userId,
                    'exception' => get_class($e),
                ]
            );

            return response()->json([
                'message' => 'Wallet registration failed. The address may already be registered or the challenge may have expired.',
            ], 422);
        }
    }
}
