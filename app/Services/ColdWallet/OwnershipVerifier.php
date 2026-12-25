<?php

namespace App\Services\ColdWallet;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class OwnershipVerifier
{
    public function verify(
        string $network,
        string $address,
        string $message,
        string $signature
    ): array {
        if (!in_array(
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

        $script = base_path(
            'scripts/cold-wallet/verify-ownership.mjs'
        );

        if (!is_file($script)) {
            throw new RuntimeException(
                'Ownership verifier unavailable.'
            );
        }

        $payload = json_encode([
            'network' => $network,
            'address' => $address,
            'message' => $message,
            'signature' => $signature,
        ], JSON_THROW_ON_ERROR);

        $environment = [];

        if (PHP_OS_FAMILY === 'Windows') {
            // Prevent inheritance of HTTP and application environment.
            $inherited = array_merge(
                getenv() ?: [],
                $_SERVER,
                $_ENV
            );

            foreach (array_keys($inherited) as $key) {
                if (is_string($key)) {
                    $environment[$key] = false;
                }
            }

            // Preserve only required Windows environment variables.
            foreach ([
                         'SystemRoot',
                         'WINDIR',
                         'ComSpec',
                         'PATH',
                         'PATHEXT',
                         'TEMP',
                         'TMP',
                         'SystemDrive',
                     ] as $key) {
                $value = getenv($key, true);

                if (is_string($value) && $value !== '') {
                    $environment[$key] = $value;
                }
            }
        }

        $process = new Process(
            [
                config('cold_wallet.node_binary'),
                $script,
            ],
            base_path(),
            $environment
        );

        $process->setTimeout(
            (float) config(
                'cold_wallet.verification_timeout',
                10
            )
        );

        $process->setInput($payload);

        try {
            $process->run();

            if (!$process->isSuccessful()) {
                $stderr = $process->getErrorOutput();

                $result = json_decode(
                    $process->getOutput(),
                    true
                );

                Log::warning(
                    'Cold wallet Node verifier failed.',
                    [
                        'network' => $network,
                        'exit_code' => $process->getExitCode(),
                        'node_binary' => config(
                            'cold_wallet.node_binary'
                        ),
                        'proof_rejected' =>
                            ($result['valid'] ?? null) === false,
                        'module_not_found' =>
                            str_contains($stderr, 'ERR_MODULE_NOT_FOUND'),
                        'permission_denied' =>
                            str_contains($stderr, 'EACCES'),
                        'stderr_length' => strlen($stderr),

                        'stderr' => app()->environment('local')
                            ? substr($stderr, 0, 4000)
                            : null,

                        'stdout_length' => strlen(
                            $process->getOutput()
                        ),
                    ]
                );

                throw new RuntimeException(
                    'Ownership verification failed.'
                );
            }

            $result = json_decode(
                $process->getOutput(),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

        } catch (Throwable $e) {
            Log::warning(
                'Cold wallet ownership verification rejected.',
                [
                    'network' => $network,
                    'exception' => get_class($e),
                ]
            );

            throw new RuntimeException(
                'Wallet ownership could not be verified.'
            );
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
