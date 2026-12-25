<?php

namespace App\Services\ColdWallet;

use App\Models\Wallet;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ColdWalletRegistration
{
    public function __construct(
        private readonly OwnershipVerifier $verifier,
        private readonly RegistrationChallenge $challenges
    ) {
    }

    public function register(
        int $userId,
        string $sessionId,
        string $challengeId,
        string $signature,
        string $label = ''
    ): Wallet {
        if (
            $userId <= 0
            || $sessionId === ''
            || !Str::isUuid($challengeId)
        ) {
            throw new RuntimeException(
                'Invalid registration request.'
            );
        }

        if (mb_strlen($label) > 255) {
            throw new RuntimeException(
                'Wallet label is too long.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Load server-issued challenge
        |--------------------------------------------------------------------------
        */

        $challenge = DB::table(
            'cold_wallet_challenges'
        )
            ->where('id', $challengeId)
            ->where('user_id', $userId)
            ->first();

        $this->validateChallenge(
            $challenge,
            $sessionId
        );

        /*
        |--------------------------------------------------------------------------
        | Verify ownership outside the database transaction
        |--------------------------------------------------------------------------
        */

        $verified = $this->verifier->verify(
            $challenge->network,
            $challenge->address,
            $challenge->message,
            $signature
        );

        $network = $verified['network'];

        $address = $this->challenges
            ->normalizeAddress(
                $network,
                $verified['number']
            );

        /*
        |--------------------------------------------------------------------------
        | Serialize registrations for the same address
        |--------------------------------------------------------------------------
        |
        | MariaDB/MySQL named lock.
        | This protects concurrent registrations through this service.
        |
        */

        $lockName = 'zaya:cold:'.substr(
                hash(
                    'sha256',
                    $network.':'.$address
                ),
                0,
                48
            );

        $connection = DB::connection();

        if ($connection->transactionLevel() !== 0) {
            throw new RuntimeException(
                'Registration requires an independent transaction.'
            );
        }

        $lock = $connection->selectOne(
            'SELECT GET_LOCK(?, 5) AS acquired',
            [$lockName],
            false
        );

        if ((int) ($lock->acquired ?? 0) !== 1) {
            throw new RuntimeException(
                'Wallet registration is busy.'
            );
        }

        try {
            return $connection->transaction(
                function () use (
                    $userId,
                    $sessionId,
                    $challengeId,
                    $challenge,
                    $verified,
                    $network,
                    $address,
                    $label,
                    $connection
                ) {
                    /*
                    |--------------------------------------------------------------------------
                    | Lock and revalidate the challenge
                    |--------------------------------------------------------------------------
                    */

                    $lockedChallenge = $connection
                        ->table('cold_wallet_challenges')
                        ->where('id', $challengeId)
                        ->where('user_id', $userId)
                        ->lockForUpdate()
                        ->first();

                    $this->validateChallenge(
                        $lockedChallenge,
                        $sessionId
                    );

                    if (
                        !hash_equals(
                            $challenge->message,
                            $lockedChallenge->message
                        )
                        || $lockedChallenge->network !== $network
                        || $lockedChallenge->address !== $address
                    ) {
                        throw new RuntimeException(
                            'Registration challenge changed.'
                        );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Prevent personal wallet conflicts
                    |--------------------------------------------------------------------------
                    */

                    $existing = $connection
                        ->table('wallets')
                        ->where('network', $network);

                    if ($network === 'ethereum') {
                        $existing->whereRaw(
                            'LOWER(number) = ?',
                            [$address]
                        );
                    } else {
                        $existing->whereRaw(
                            'BINARY number = ?',
                            [$address]
                        );
                    }

                    if ($existing->exists()) {
                        throw new RuntimeException(
                            'Wallet address is already registered.'
                        );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Prevent merchant wallet conflicts
                    |--------------------------------------------------------------------------
                    */

                    $merchant = $connection
                        ->table('merchant_wallets')
                        ->where('network', $network);

                    if ($network === 'ethereum') {
                        $merchant->whereRaw(
                            'LOWER(number) = ?',
                            [$address]
                        );
                    } else {
                        $merchant->whereRaw(
                            'BINARY number = ?',
                            [$address]
                        );
                    }

                    if ($merchant->exists()) {
                        throw new RuntimeException(
                            'Wallet address is already registered.'
                        );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Register public wallet data only
                    |--------------------------------------------------------------------------
                    */

                    $wallet = new Wallet();

                    $wallet->setConnection(
                        $connection->getName()
                    );

                    $wallet->user_id = $userId;
                    $wallet->status = 1;
                    $wallet->is_hidden = false;

                    $wallet->number = $verified['number'];
                    $wallet->hex = $verified['hex'];
                    $wallet->network = $network;
                    $wallet->label = trim($label);

                    $wallet->storage_type =
                        Wallet::STORAGE_COLD;

                    $wallet->publicKey =
                        $verified['publicKey'];

                    $wallet->privateKey = null;

                    if (!$wallet->save()) {
                        throw new RuntimeException(
                            'Wallet registration failed.'
                        );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Consume challenge atomically
                    |--------------------------------------------------------------------------
                    */

                    $updated = $connection
                        ->table('cold_wallet_challenges')
                        ->where('id', $challengeId)
                        ->whereNull('consumed_at')
                        ->update([
                            'consumed_at' => now(),
                            'updated_at' => now(),
                        ]);

                    if ($updated !== 1) {
                        throw new RuntimeException(
                            'Registration challenge already consumed.'
                        );
                    }

                    return $wallet;
                }
            );

        } finally {
            $connection->selectOne(
                'SELECT RELEASE_LOCK(?) AS released',
                [$lockName],
                false
            );
        }
    }

    private function validateChallenge(
        ?object $challenge,
        string $sessionId
    ): void {
        if (!$challenge) {
            throw new RuntimeException(
                'Registration challenge unavailable.'
            );
        }

        if (!hash_equals(
            $challenge->session_hash,
            $this->challenges->sessionHash(
                $sessionId
            )
        )) {
            throw new RuntimeException(
                'Invalid registration session.'
            );
        }

        if ($challenge->consumed_at !== null) {
            throw new RuntimeException(
                'Registration challenge already consumed.'
            );
        }

        if (
            Carbon::parse($challenge->expires_at)
                ->lessThanOrEqualTo(now())
        ) {
            throw new RuntimeException(
                'Registration challenge expired.'
            );
        }
    }
}
