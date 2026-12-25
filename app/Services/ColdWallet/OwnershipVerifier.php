<?php

namespace App\Services\ColdWallet;

use App\Services\Security\InternalHmac;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class OwnershipVerifier
{
    public function verify(
        string $network,
        string $address,
        string $message,
        string $signature
    ): array {
        if (!in_array($network, ['ethereum', 'tron'], true) || !in_array(
            $network,
            config('cold_wallet.networks', []),
            true
        )) {
            throw new RuntimeException(
                'Unsupported wallet network.'
            );
        }

        if (
            $message === ''
            || strlen($message) > 4096
        ) {
            throw new RuntimeException(
                'Invalid ownership message.'
            );
        }

        if (!preg_match(
            '/^0x[0-9a-fA-F]{130}$/D',
            $signature
        )) {
            throw new RuntimeException(
                'Invalid ownership signature.'
            );
        }

        $addressPattern = $network === 'ethereum'
            ? '/^0x[0-9a-fA-F]{40}$/D'
            : '/^T[1-9A-HJ-NP-Za-km-z]{33}$/D';

        if (!preg_match($addressPattern, $address)) {
            throw new RuntimeException(
                'Invalid wallet address.'
            );
        }

        $url = rtrim((string) config("services.$network.url"), '/');
        $secret = (string) config("services.$network.secret");

        // A fixed internal endpoint; never send proof or HMAC to a remote host.
        if (!preg_match('~^http://(?:127\.0\.0\.1|localhost|\[::1\]):[0-9]{1,5}$~D', $url)
            || strlen($secret) < 64) {
            throw new RuntimeException('Ownership verifier unavailable.');
        }

        $path = '/cold-wallet/ownership';
        $payload = json_encode([
            'network' => $network,
            'address' => $address,
            'message' => $message,
            'signature' => $signature,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        try {
            $response = Http::withHeaders(
                InternalHmac::sign($secret, 'POST', $path, $payload)
            )
                ->acceptJson()
                ->withoutRedirecting()
                ->withOptions(['proxy' => ''])
                ->connectTimeout(3)
                ->timeout((float) config('cold_wallet.verification_timeout', 10))
                ->withBody($payload, 'application/json')
                ->post($url.$path);

            $body = $response->json();
            if (!$response->successful()
                || !is_array($body)
                || ($body['ok'] ?? null) !== true
                || !is_array($body['data'] ?? null)) {
                Log::warning('Cold wallet ownership gateway rejected.', [
                    'network' => $network,
                    'http_status' => $response->status(),
                ]);
                throw new RuntimeException('Ownership verification failed.');
            }

            $result = $body['data'];
        } catch (Throwable $e) {
            Log::warning('Cold wallet ownership verification rejected.', [
                'network' => $network,
                'exception' => get_class($e),
            ]);
            throw new RuntimeException('Wallet ownership could not be verified.');
        }

        if (
            !is_array($result)
            || ($result['valid'] ?? false) !== true
            || ($result['network'] ?? null) !== $network
        ) {
            throw new RuntimeException(
                'Invalid ownership verification response.'
            );
        }

        $recoveredAddress = $result['address'] ?? null;
        $publicKey = $result['publicKey'] ?? null;
        $hex = $result['hex'] ?? null;

        if (
            !is_string($recoveredAddress)
            || !is_string($publicKey)
            || !is_string($hex)
        ) {
            throw new RuntimeException(
                'Incomplete ownership verification response.'
            );
        }

        $matches = $network === 'ethereum'
            ? hash_equals(
                strtolower($address),
                strtolower($recoveredAddress)
            )
            : hash_equals(
                $address,
                $recoveredAddress
            );

        if (!$matches) {
            throw new RuntimeException(
                'Wallet ownership address mismatch.'
            );
        }

        if (!preg_match(
            '/^0x04[0-9a-fA-F]{128}$/D',
            $publicKey
        )) {
            throw new RuntimeException(
                'Invalid recovered public key.'
            );
        }

        $hexPattern = $network === 'tron'
            ? '/^41[0-9a-f]{40}$/D'
            : '/^[0-9a-f]{40}$/D';

        if (!preg_match($hexPattern, $hex)) {
            throw new RuntimeException(
                'Invalid recovered HEX address.'
            );
        }

        return [
            'network' => $network,
            'number' => $recoveredAddress,
            'publicKey' => $publicKey,
            'hex' => $hex,
        ];
    }
}
