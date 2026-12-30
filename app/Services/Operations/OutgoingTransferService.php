<?php

namespace App\Services\Operations;

use App\Models\Wallet;
use App\Models\MerchantWallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Durable, fail-closed submission journal.
 * No automatic retry of broadcasts.
 */
class OutgoingTransferService
{
    public function submit(
        string $id,
        int $userId,
        string $walletType,
        int $walletId,
        string $network,
        string $asset,
        string $recipient,
        string $amount,
        callable $broadcast,
        string $securityAnswer = ''
    ): array {
        /*
        |--------------------------------------------------------------------------
        | Operation identity
        |--------------------------------------------------------------------------
        */

        if (
            !Str::isUuid($id)
            || !in_array(
                $walletType,
                ['wallet', 'merchant_wallet'],
                true
            )
        ) {
            throw new RuntimeException(
                'Invalid operation identity.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Network and asset validation
        |--------------------------------------------------------------------------
        */

        $asset = strtoupper($asset);

        $allowed = [
            'tron' => ['TRX', 'USDT'],
            'ethereum' => ['ETH', 'USDT', 'USDC'],
        ];

        if (!in_array($asset, $allowed[$network] ?? [], true)) {
            throw new RuntimeException(
                'Unsupported asset.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Amount validation
        |--------------------------------------------------------------------------
        */

        $decimals = $asset === 'ETH' ? 18 : 6;

        if (
            !preg_match(
                '/^[0-9]{1,18}(?:\.[0-9]{1,'.$decimals.'})?$/D',
                $amount
            )
            || !preg_match('/[1-9]/', $amount)
        ) {
            throw new RuntimeException(
                'Invalid amount.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Recipient validation
        |--------------------------------------------------------------------------
        */

        if ($network === 'ethereum') {
            if (
                !preg_match(
                    '/^0x[0-9a-fA-F]{40}$/D',
                    $recipient
                )
                || strtolower($recipient) ===
                '0x'.str_repeat('0', 40)
            ) {
                throw new RuntimeException(
                    'Invalid recipient.'
                );
            }

            $recipient = strtolower($recipient);

        } elseif (
            !preg_match(
                '/^T[1-9A-HJ-NP-Za-km-z]{33}$/D',
                $recipient
            )
        ) {
            throw new RuntimeException(
                'Invalid recipient.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Require a committed submission journal
        |--------------------------------------------------------------------------
        */

        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException(
                'Broadcast requires a committed journal.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Claim outgoing transfer
        |--------------------------------------------------------------------------
        */

        $claim = DB::transaction(function () use (
            $id,
            $userId,
            $walletType,
            $walletId,
            $network,
            $asset,
            $recipient,
            $amount
        ) {
            /*
            |--------------------------------------------------------------------------
            | Load and lock the wallet
            |--------------------------------------------------------------------------
            */

            $wallet = $walletType === 'wallet'
                ? Wallet::whereKey($walletId)
                    ->where('user_id', $userId)
                    ->lockForUpdate()
                    ->firstOrFail()
                : MerchantWallet::whereKey($walletId)
                    ->whereHas(
                        'merchant',
                        fn ($q) => $q
                            ->whereIn('status', [1, 2])
                            ->whereHas(
                                'users',
                                fn ($u) => $u->where(
                                    'users.id',
                                    $userId
                                )
                            )
                    )
                    ->lockForUpdate()
                    ->firstOrFail();

            /*
            |--------------------------------------------------------------------------
            | Validate wallet network
            |--------------------------------------------------------------------------
            */

            if ($wallet instanceof MerchantWallet) {
                \App\Services\Operations\Balances\MerchantPayoutReservations::guardWallet($wallet);
            }

            // Once verified receipts are reserved for collection, a manual transfer
            // from the same deposit wallet would invalidate that reservation.
            if ($wallet instanceof MerchantWallet && (int)$wallet->status===1
                && \Illuminate\Support\Facades\Schema::hasTable('merchant_sweep_batches')
                && DB::table('merchant_sweep_batches')->where('active_wallet_id',$wallet->id)->lockForUpdate()->first(['id'])) {
                throw new RuntimeException('Deposit wallet reserved for merchant collection.');
            }

            if ($wallet->network !== $network) {
                throw new RuntimeException(
                    'Network mismatch.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Cold Wallet protection
            |--------------------------------------------------------------------------
            |
            | Cold wallets must never use the legacy server-side signer.
            | Their private keys must remain on the client device.
            |
            | Merchant wallets are not affected by this restriction.
            |
            */

            if ($wallet instanceof Wallet) {
                if ($wallet->isCold()) {
                    throw new RuntimeException(
                        'Cold wallet requires client-side transaction signing.'
                    );
                }

                if (!$wallet->isHot()) {
                    throw new RuntimeException(
                        'Unsupported wallet storage type.'
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Validate server-side signer
            |--------------------------------------------------------------------------
            */

            if (
                RecipientAddress::canonical(
                    $network,
                    $wallet->number
                ) === null
                || !($wallet->privateKey ?? $wallet->private_key)
            ) {
                throw new RuntimeException(
                    'Wallet signer unavailable.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Normalize sender address
            |--------------------------------------------------------------------------
            */

            $sender = $network === 'ethereum'
                ? strtolower($wallet->number)
                : $wallet->number;

            /*
            |--------------------------------------------------------------------------
            | Generate immutable operation fingerprint
            |--------------------------------------------------------------------------
            */

            $fingerprint = hash(
                'sha256',
                json_encode(
                    [
                        $userId,
                        $walletType,
                        $walletId,
                        $network,
                        $asset,
                        $sender,
                        $recipient,
                        $amount,
                    ],
                    JSON_THROW_ON_ERROR
                )
            );

            /*
            |--------------------------------------------------------------------------
            | Prevent duplicate operation submission
            |--------------------------------------------------------------------------
            */

            $existing = DB::table('outgoing_transfer_attempts')
                ->where('id', $id)
                ->first();

            if ($existing) {
                if (
                    !hash_equals(
                        $existing->request_hash,
                        $fingerprint
                    )
                ) {
                    throw new RuntimeException(
                        'Operation identity conflict.'
                    );
                }

                return false;
            }

            /*
            |--------------------------------------------------------------------------
            | Create durable submission journal
            |--------------------------------------------------------------------------
            */

            DB::table('outgoing_transfer_attempts')->insert([
                'id' => $id,
                'user_id' => $userId,
                'wallet_type' => $walletType,
                'wallet_id' => $walletId,

                'network' => $network,
                'sender' => $sender,
                'recipient' => $recipient,
                'asset' => $asset,
                'amount' => $amount,

                'request_hash' => $fingerprint,
                'status' => 'processing',

                'active_sender' => hash(
                    'sha256',
                    $network.':'.$sender
                ),

                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [$wallet, $fingerprint];
        });

        if (!$claim) {
            throw new RuntimeException(
                'Operation already exists. Do not retry.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Preflight and withdrawal authorization
        |--------------------------------------------------------------------------
        */

        try {
            [$wallet, $fingerprint] = $claim;

            $balance = app(OutgoingPreflight::class)->check(
                $network,
                $asset,
                $wallet->number,
                $recipient,
                $amount
            );

            app(WithdrawalAuthorization::class)->authorize(
                $userId,
                $fingerprint,
                TransferEvidence::units(
                    $amount,
                    $decimals
                ),
                $balance,
                $securityAnswer
            );

            if ($wallet instanceof MerchantWallet) {
                \App\Services\Operations\Fees\MerchantFeeLiabilities::guardLegacy($wallet,$asset,$recipient,$amount);
            }

        } catch (\Throwable $e) {
            if ($e instanceof WithdrawalChallengeRequired) {
                // Authorization is incomplete and broadcast has not started.
                // Remove only this operation's provisional claim.
                $released = DB::table('outgoing_transfer_attempts')
                    ->where('id', $id)
                    ->where('user_id', $userId)
                    ->where('wallet_type', $walletType)
                    ->where('wallet_id', $walletId)
                    ->where('request_hash', $fingerprint)
                    ->where('status', 'processing')
                    ->whereNull('tx_hash')
                    ->delete();

                if ($released !== 1) {
                    throw new RuntimeException(
                        'Unable to release provisional authorization claim.'
                    );
                }

                throw $e;
            }

            DB::table('outgoing_transfer_attempts')
                ->where('id', $id)
                ->where('status', 'processing')
                ->update([
                    'status' => 'failed',
                    'active_sender' => null,
                    'updated_at' => now(),
                ]);

            throw new RuntimeException(
                'Preflight rejected: check balance, fee and network availability. No broadcast attempted.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Broadcast transaction
        |--------------------------------------------------------------------------
        */

        try {
            $response = $broadcast($wallet);

            /*
            |--------------------------------------------------------------------------
            | Extract transaction hash
            |--------------------------------------------------------------------------
            */

            $hash =
                $response['data']['hash']
                ?? $response['data']['txHash']
                ?? $response['data']['txid']
                ?? $response['hash']
                ?? $response['txHash']
                ?? $response['txid']
                ?? null;

            /*
            |--------------------------------------------------------------------------
            | Validate broadcast response
            |--------------------------------------------------------------------------
            */

            $valid = is_string($hash)
                && preg_match(
                    $network === 'ethereum'
                        ? '/^0x[a-fA-F0-9]{64}$/D'
                        : '/^[a-fA-F0-9]{64}$/D',
                    $hash
                );

            if (
                !$valid
                || (
                    $network === 'tron'
                    && ($response['code'] ?? null) !== 'SUCCESS'
                )
            ) {
                throw new RuntimeException(
                    'Uncertain broadcast result.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Mark operation as submitted
            |--------------------------------------------------------------------------
            */

            DB::table('outgoing_transfer_attempts')
                ->where('id', $id)
                ->where('status', 'processing')
                ->update([
                    'status' => 'submitted',
                    'tx_hash' => strtolower($hash),
                    'updated_at' => now(),
                ]);

            return $response;

        } catch (\Throwable $e) {
            /*
            |--------------------------------------------------------------------------
            | Uncertain broadcast result
            |--------------------------------------------------------------------------
            |
            | Do not release active_sender.
            | Do not automatically retry the transaction.
            | Reconciliation is required.
            |
            */

            DB::table('outgoing_transfer_attempts')
                ->where('id', $id)
                ->where('status', 'processing')
                ->update([
                    'status' => 'unknown',
                    'updated_at' => now(),
                ]);

            throw new RuntimeException(
                'Submission uncertain. Do not retry; reconciliation required.'
            );
        }
    }
}
