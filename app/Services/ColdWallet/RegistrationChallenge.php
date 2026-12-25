<?php

namespace App\Services\ColdWallet;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class RegistrationChallenge
{
    public function issue(
        int $userId,
        string $sessionId,
        string $network,
        string $address
    ): array {
        if ($userId <= 0 || $sessionId === '') {
            throw new RuntimeException(
                'Invalid registration session.'
            );
        }

        if (!in_array(
            $network,
            config('cold_wallet.networks', []),
            true
        )) {
            throw new RuntimeException(
                'Unsupported wallet network.'
            );
        }

        $address = $this->normalizeAddress(
            $network,
            $address
        );

        $id = (string) Str::uuid();

        $nonce = bin2hex(random_bytes(32));

        $issuedAt = now();

        $expiresAt = $issuedAt->copy()->addSeconds(
            (int) config(
                'cold_wallet.challenge_ttl',
                300
            )
        );

        $sessionHash = $this->sessionHash(
            $sessionId
        );

        $message = implode("\n", [
            'ZAYA Cold Wallet Registration v1',
            'Purpose: Register wallet ownership only',
            'This signature does not authorize a payment.',
            'Application: '.config('app.url'),
            'User: '.$userId,
            'Network: '.$network,
            'Address: '.$address,
            'Challenge: '.$id,
            'Nonce: '.$nonce,
            'Issued at: '.$issuedAt->toIso8601String(),
            'Expires at: '.$expiresAt->toIso8601String(),
        ]);

        DB::table('cold_wallet_challenges')->insert([
            'id' => $id,
            'user_id' => $userId,
            'session_hash' => $sessionHash,
            'network' => $network,
            'address' => $address,
            'message' => $message,
            'expires_at' => $expiresAt,
            'consumed_at' => null,
            'created_at' => $issuedAt,
            'updated_at' => $issuedAt,
        ]);

        return [
            'challenge_id' => $id,
            'network' => $network,
            'address' => $address,
            'message' => $message,
            'expires_at' => $expiresAt
                ->toIso8601String(),
        ];
    }

    public function normalizeAddress(
        string $network,
        string $address
    ): string {
        if ($network === 'ethereum') {
            if (
                !preg_match(
                    '/^0x[0-9a-fA-F]{40}$/D',
                    $address
                )
                || strtolower($address) ===
                '0x'.str_repeat('0', 40)
            ) {
                throw new RuntimeException(
                    'Invalid Ethereum address.'
                );
            }

            return strtolower($address);
        }

        if ($network === 'tron') {
            if (!preg_match(
                '/^T[1-9A-HJ-NP-Za-km-z]{33}$/D',
                $address
            )) {
                throw new RuntimeException(
                    'Invalid TRON address.'
                );
            }

            return $address;
        }

        throw new RuntimeException(
            'Unsupported wallet network.'
        );
    }

    public function sessionHash(
        string $sessionId
    ): string {
        return hash_hmac(
            'sha256',
            'cold-wallet-registration:'.$sessionId,
            (string) config('app.key')
        );
    }
}
