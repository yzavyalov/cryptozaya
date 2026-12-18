<?php

namespace App\Services\Ethereum;

use App\Services\EncodeService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class EthereumService
{
    protected array $tokens;

    public function __construct()
    {
        $this->tokens = [
            'USDT' => [
                'address' => config('services.ethereum.tokens.usdt'),
                'decimals' => 6,
            ],
            'USDC' => [
                'address' => config('services.ethereum.tokens.usdc'),
                'decimals' => 6,
            ],
        ];
    }

    /**
     * Remove sensitive information from logs.
     */
    protected function sanitizeForLog(array $payload): array
    {
        $sanitized = $payload;

        foreach ($sanitized as $key => $value) {
            if (in_array(strtolower((string) $key), [
                'privatekey',
                'private_key',
                'encrypted_private_key',
                'secret',
                'signature',
                'x-signature',
                'authorization',
            ], true)) {
                $sanitized[$key] = '[hidden]';

                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeForLog($value);
            }
        }

        return $sanitized;
    }

    /**
     * Extract a safe error message from the Gateway response.
     */
    protected function extractErrorMessage(
        $response,
        ?array $data = null,
        string $default = 'Ethereum blockchain service unavailable'
    ): string {
        $error = $data['error'] ?? null;

        if (is_array($error)) {
            $error = $error['message'] ?? null;
        }

        if (!is_string($error) || trim($error) === '') {
            $error = $data['message'] ?? null;
        }

        if (!is_string($error) || trim($error) === '') {
            return $default . ' (HTTP ' . $response->status() . ')';
        }

        return $error;
    }

    /**
     * Get Ethereum Gateway URL.
     */
    protected function getServiceUrl(): string
    {
        $url = rtrim(
            trim((string) config('services.ethereum.url')),
            '/'
        );

        if ($url === '') {
            throw new \RuntimeException(
                'Ethereum service URL is not configured'
            );
        }

        return $url;
    }

    /**
     * Generate HMAC authentication headers.
     */
    protected function buildSignedHeaders(
        string $method,
        string $path,
        string $body = ''
    ): array {
        $secret = (string) config('services.ethereum.secret');

        if (strlen($secret) < 64) {
            throw new \RuntimeException(
                'Ethereum service secret is not configured'
            );
        }

        $timestamp = (string) time();

        $nonce = bin2hex(random_bytes(16));

        $bodyHash = hash('sha256', $body);

        $payload = implode("\n", [
            strtoupper($method),
            $path,
            $timestamp,
            $nonce,
            $bodyHash,
        ]);

        $signature = hash_hmac(
            'sha256',
            $payload,
            $secret
        );

        return [
            'X-Signature' => $signature,
            'X-Timestamp' => $timestamp,
            'X-Nonce' => $nonce,
            'Accept' => 'application/json',
        ];
    }

    /**
     * Send a signed POST request to Ethereum Gateway.
     */
    protected function postToNode(
        string $path,
        array $body = []
    ): array {
        $url = $this->getServiceUrl();

        $jsonBody = json_encode(
            (object) $body,
            JSON_UNESCAPED_SLASHES |
            JSON_UNESCAPED_UNICODE |
            JSON_THROW_ON_ERROR
        );

        $headers = $this->buildSignedHeaders(
            'POST',
            $path,
            $jsonBody
        );

        Log::info('Ethereum node POST request', [
            'path' => $path,
            'body' => $this->sanitizeForLog($body),
        ]);

        $response = Http::withHeaders($headers)
            ->withoutRedirecting()
            ->connectTimeout(10)
            ->timeout(60)
            ->withBody($jsonBody, 'application/json')
            ->post($url . $path);

        $data = $response->json();

        Log::info('Ethereum node POST response', [
            'path' => $path,
            'status' => $response->status(),
            'ok' => is_array($data)
                ? ($data['ok'] ?? $data['success'] ?? null)
                : null,
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException(
                $this->extractErrorMessage(
                    $response,
                    is_array($data) ? $data : null,
                    'Ethereum blockchain service unavailable'
                )
            );
        }

        if (!is_array($data)) {
            throw new \RuntimeException(
                'Invalid Ethereum Gateway response'
            );
        }

        if (($data['ok'] ?? $data['success'] ?? false) !== true) {
            throw new \RuntimeException(
                $this->extractErrorMessage(
                    $response,
                    $data,
                    'Ethereum transaction rejected'
                )
            );
        }

        return $data;
    }

    /**
     * Send a signed GET request to Ethereum Gateway.
     */
    protected function getFromNode(
        string $path,
        array $query = []
    ): array {
        $url = $this->getServiceUrl();

        $requestPath = $path;

        if (!empty($query)) {
            $requestPath .= '?' . http_build_query(
                    $query,
                    '',
                    '&',
                    PHP_QUERY_RFC3986
                );
        }

        $headers = $this->buildSignedHeaders(
            'GET',
            $requestPath
        );

        $response = Http::withHeaders($headers)
            ->withoutRedirecting()
            ->connectTimeout(10)
            ->timeout(30)
            ->get($url . $requestPath);

        $data = $response->json();

        Log::info('Ethereum node GET response', [
            'path' => $path,
            'status' => $response->status(),
            'query' => $this->sanitizeForLog($query),
            'ok' => is_array($data)
                ? ($data['ok'] ?? $data['success'] ?? null)
                : null,
        ]);

        if (!$response->successful()) {
            throw new \RuntimeException(
                $this->extractErrorMessage(
                    $response,
                    is_array($data) ? $data : null,
                    'Ethereum node GET failed'
                )
            );
        }

        if (!is_array($data)) {
            throw new \RuntimeException(
                'Invalid Ethereum Gateway response'
            );
        }

        if (($data['ok'] ?? $data['success'] ?? false) !== true) {
            throw new \RuntimeException(
                $this->extractErrorMessage(
                    $response,
                    $data,
                    'Ethereum GET request rejected'
                )
            );
        }

        return $data;
    }

    /**
     * Validate Ethereum address format.
     */
    protected function validateAddress(string $address): string
    {
        $address = trim($address);

        if (!preg_match('/^0x[a-fA-F0-9]{40}$/D', $address)) {
            throw new \RuntimeException(
                'Invalid Ethereum address'
            );
        }

        return $address;
    }

    /**
     * Validate recipient address.
     */
    protected function validateRecipient(string $address): string
    {
        $address = $this->validateAddress($address);

        if (strtolower($address) === '0x' . str_repeat('0', 40)) {
            throw new \RuntimeException(
                'Invalid recipient: zero address'
            );
        }

        return $address;
    }

    /**
     * Get configured ERC-20 token.
     */
    protected function getTokenConfig(string $asset): array
    {
        $asset = strtoupper(trim($asset));

        if (!isset($this->tokens[$asset])) {
            throw new \RuntimeException(
                "Unknown token {$asset}"
            );
        }

        $token = $this->tokens[$asset];

        if (empty($token['address'])) {
            throw new \RuntimeException(
                "Token contract for {$asset} is not configured"
            );
        }

        $token['address'] = $this->validateAddress(
            $token['address']
        );

        return $token;
    }

    /**
     * Create Ethereum wallet.
     */
    public function createWallet(): array
    {
        return $this->postToNode('/wallet/create');
    }

    /**
     * Get ETH, USDT and USDC balances.
     */
    public function getAllBalances(string $address): array
    {
        $address = $this->validateAddress($address);

        $eth = $this->getETHBalance($address);

        $balances = [
            'ETH' => $eth['balance_eth'],
        ];

        foreach ($this->tokens as $symbol => $token) {
            if (empty($token['address'])) {
                $balances[$symbol] = '0';

                continue;
            }

            try {
                $raw = $this->erc20Balance(
                    $symbol,
                    $address
                );

                $balances[$symbol] = $this->formatToken(
                    $raw,
                    (int) $token['decimals']
                );
            } catch (\Throwable $e) {
                Log::warning('ERC20 balance read failed', [
                    'symbol' => $symbol,
                    'address' => $address,
                    'contract' => $token['address'],
                    'exception' => get_class($e),
                ]);

                // Preserve the existing response format.
                $balances[$symbol] = '0';
            }
        }

        return [
            'balances' => $balances,
        ];
    }

    /**
     * Get native ETH balance.
     */
    public function getETHBalance(string $address): array
    {
        $address = $this->validateAddress($address);

        $response = $this->getFromNode(
            "/balance/{$address}"
        );

        $data = $response['data'] ?? $response;

        if (
            !isset($data['balance_eth']) ||
            !isset($data['balance_wei'])
        ) {
            throw new \RuntimeException(
                'Invalid ETH balance response'
            );
        }

        return [
            'balance_eth' => (string) $data['balance_eth'],
            'balance_wei' => (string) $data['balance_wei'],
        ];
    }

    /**
     * Get balance of a selected asset.
     */
    public function getTokenBalance(
        string $token,
        string $address
    ): array {
        $token = strtoupper(trim($token));

        $address = $this->validateAddress($address);

        if ($token === 'ETH') {
            return $this->getETHBalance($address);
        }

        $tokenConfig = $this->getTokenConfig($token);

        $raw = $this->erc20Balance(
            $token,
            $address
        );

        return [
            'balance' => $this->formatToken(
                $raw,
                (int) $tokenConfig['decimals']
            ),
            'raw_balance' => $raw,
            'decimals' => (int) $tokenConfig['decimals'],
        ];
    }

    /**
     * Get ERC-20 balance in smallest token units.
     */
    public function erc20Balance(
        string $token,
        string $wallet
    ): string {
        $token = strtoupper(trim($token));

        $this->getTokenConfig($token);

        $wallet = $this->validateAddress($wallet);

        $response = $this->getFromNode(
            "/token-balance/{$token}/{$wallet}"
        );

        $data = $response['data'] ?? $response;

        $raw = $data['balance']
            ?? $data['raw_balance']
            ?? $data['amount']
            ?? null;

        if (
            $raw === null ||
            !preg_match('/^\d+$/D', (string) $raw)
        ) {
            throw new \RuntimeException(
                'Invalid ERC20 balance response'
            );
        }

        return (string) $raw;
    }

    /**
     * Convert smallest token units to a decimal string.
     *
     * No floating-point arithmetic is used.
     */
    public function formatToken(
        string $raw,
        int $decimals
    ): string {
        $raw = trim($raw);

        if ($decimals < 0 || $decimals > 255) {
            throw new \RuntimeException(
                'Invalid token decimals'
            );
        }

        if (!preg_match('/^\d+$/D', $raw)) {
            throw new \RuntimeException(
                'Invalid raw token amount'
            );
        }

        $raw = ltrim($raw, '0');

        if ($raw === '') {
            return '0';
        }

        if ($decimals === 0) {
            return $raw;
        }

        $raw = str_pad(
            $raw,
            $decimals + 1,
            '0',
            STR_PAD_LEFT
        );

        $whole = substr($raw, 0, -$decimals);

        $fraction = substr($raw, -$decimals);

        $fraction = rtrim($fraction, '0');

        return $fraction === ''
            ? $whole
            : $whole . '.' . $fraction;
    }

    /**
     * Send ETH, USDT or USDC.
     */
    public function send(
        string $asset,
        string $privateKey,
        string $to,
        string $amount,
        string $sender
    ): array {
        $asset = strtoupper(trim($asset));
        $sender = $this->validateAddress($sender);
        \App\Services\Operations\TransferForm::validate('ethereum',$asset,$amount,$to);

        $to = $this->validateRecipient($to);

        $amount = trim($amount);

        if ($asset === 'ETH') {
            $decimals = 18;

            $token = null;
        } else {
            $token = $this->getTokenConfig($asset);

            $decimals = (int) $token['decimals'];
        }

        $amountRaw = $this->toTokenUnits(
            $amount,
            $decimals
        );

        if ($amountRaw === '0') {
            throw new \RuntimeException(
                'Amount must be greater than zero'
            );
        }

        $decodedKey = EncodeService::decrypte(
            $privateKey
        );

        if (empty($decodedKey)) {
            throw new \RuntimeException(
                'Private key could not be decrypted'
            );
        }

        // Send native ETH.

        if ($asset === 'ETH') {
            return $this->postToNode('/send', [
                'encrypted_private_key' => $decodedKey,
                'expected_sender' => $sender,
                'to' => $to,
                'amount' => $amount,
            ]);
        }

        // Send ERC-20 tokens.

        return $this->postToNode('/send-token', [
            'asset' => $asset,
            'contract' => $token['address'],
            'privateKey' => $decodedKey,
            'expected_sender' => $sender,
            'to' => $to,
            'amount' => $amount,
        ]);
    }

    /**
     * Get transaction information by hash.
     */
    public function getTransactionInfo(
        string $txHash
    ): ?array {
        $txHash = trim($txHash);

        if (!preg_match('/^0x[a-fA-F0-9]{64}$/D', $txHash)) {
            throw new \RuntimeException(
                'Invalid Ethereum transaction hash'
            );
        }

        $response = $this->getFromNode(
            "/tx/{$txHash}"
        );

        return $response['data'] ?? $response;
    }

    /**
     * Wait for Ethereum transaction confirmation.
     */
    public function waitForEthConfirmation(
        string $txHash,
        int $timeout = 60
    ): bool {
        $startedAt = time();

        $attempt = 0;

        $sleepSeconds = 2;

        while ((time() - $startedAt) < $timeout) {
            $attempt++;

            try {
                $tx = $this->getTransactionInfo(
                    $txHash
                );

                $status = $tx['status'] ?? null;

                Log::info('Checking ETH confirmation', [
                    'tx_hash' => $txHash,
                    'attempt' => $attempt,
                    'elapsed_seconds' => time() - $startedAt,
                    'status' => $status,
                    'confirmations' => $tx['confirmations'] ?? null,
                ]);

                if ($status === 'confirmed') {
                    Log::info('ETH confirmed', [
                        'tx_hash' => $txHash,
                        'attempt' => $attempt,
                        'elapsed_seconds' => time() - $startedAt,
                    ]);

                    return true;
                }

                if ($status === 'failed') {
                    Log::warning('ETH failed', [
                        'tx_hash' => $txHash,
                        'attempt' => $attempt,
                        'elapsed_seconds' => time() - $startedAt,
                    ]);

                    return false;
                }
            } catch (\Throwable $e) {
                Log::warning(
                    'Error while checking ETH confirmation',
                    [
                        'tx_hash' => $txHash,
                        'attempt' => $attempt,
                        'elapsed_seconds' => time() - $startedAt,
                        'exception' => get_class($e),
                    ]
                );
            }

            $remaining = $timeout - (time() - $startedAt);

            if ($remaining <= 0) {
                break;
            }

            sleep(min($sleepSeconds, $remaining));
        }

        Log::warning('ETH confirmation timeout reached', [
            'tx_hash' => $txHash,
            'timeout_seconds' => $timeout,
        ]);

        return false;
    }

    /**
     * Estimate transaction fee for ETH or ERC-20.
     */
    public function estimateFee(
        string $asset,
        string $from,
        string $to,
        float|string $amount
    ): array {
        $asset = strtoupper(trim($asset));

        $from = $this->validateAddress($from);

        $to = $this->validateRecipient($to);

        $amount = trim((string) $amount);

        // Native ETH fee estimation.

        if ($asset === 'ETH') {
            $amountRaw = $this->toTokenUnits(
                $amount,
                18
            );

            if ($amountRaw === '0') {
                throw new \RuntimeException(
                    'Amount must be greater than zero'
                );
            }

            return $this->postToNode('/estimate-fee', [
                'from' => $from,
                'to' => $to,
                'value' => $amount,
                'data' => '0x',
            ]);
        }

        // ERC-20 fee estimation.

        $token = $this->getTokenConfig($asset);

        $decimals = (int) $token['decimals'];

        $amountRaw = $this->toTokenUnits(
            $amount,
            $decimals
        );

        if ($amountRaw === '0') {
            throw new \RuntimeException(
                'Amount must be greater than zero'
            );
        }

        $data = $this->buildErc20TransferData(
            $to,
            $amountRaw
        );

        return $this->postToNode('/estimate-fee', [
            'from' => $from,
            'to' => $token['address'],
            'value' => '0',
            'data' => $data,
        ]);
    }

    /**
     * Build ERC-20 transfer calldata.
     */
    protected function buildErc20TransferData(
        string $to,
        string $amountRaw
    ): string {
        $to = strtolower(
            $this->validateRecipient($to)
        );

        // transfer(address,uint256)
        $methodId = 'a9059cbb';

        $encodedTo = str_pad(
            substr($to, 2),
            64,
            '0',
            STR_PAD_LEFT
        );

        $amountHex = $this->decToHex($amountRaw);

        if (strlen($amountHex) > 64) {
            throw new \RuntimeException(
                'Token amount exceeds uint256 limit'
            );
        }

        $encodedAmount = str_pad(
            $amountHex,
            64,
            '0',
            STR_PAD_LEFT
        );

        return '0x'
            . $methodId
            . $encodedTo
            . $encodedAmount;
    }

    /**
     * Convert a decimal amount to smallest token units.
     */
    protected function toTokenUnits(
        string $amount,
        int $decimals
    ): string {
        $amount = trim($amount);

        if ($decimals < 0 || $decimals > 255) {
            throw new \RuntimeException(
                'Invalid token decimals'
            );
        }

        if (
            $amount === '' ||
            !preg_match('/^\d+(\.\d+)?$/D', $amount)
        ) {
            throw new \RuntimeException(
                'Invalid amount format'
            );
        }

        [$whole, $fraction] = array_pad(
            explode('.', $amount, 2),
            2,
            ''
        );

        if (strlen($fraction) > $decimals) {
            throw new \RuntimeException(
                'Too many decimal places'
            );
        }

        $fraction = str_pad(
            $fraction,
            $decimals,
            '0',
            STR_PAD_RIGHT
        );

        $result = ltrim(
            $whole . $fraction,
            '0'
        );

        return $result === ''
            ? '0'
            : $result;
    }

    /**
     * Convert a decimal integer string to hexadecimal.
     */
    protected function decToHex(string $dec): string
    {
        $dec = trim($dec);

        if (!preg_match('/^\d+$/D', $dec)) {
            throw new \RuntimeException(
                'Invalid decimal integer'
            );
        }

        $dec = ltrim($dec, '0');

        if ($dec === '') {
            return '0';
        }

        if (
            !function_exists('bccomp') ||
            !function_exists('bcmod') ||
            !function_exists('bcdiv')
        ) {
            throw new \RuntimeException(
                'BCMath extension is required for token fee estimation'
            );
        }

        $hex = '';

        while (bccomp($dec, '0', 0) > 0) {
            $remainder = bcmod(
                $dec,
                '16',
                0
            );

            $hex = dechex((int) $remainder) . $hex;

            $dec = bcdiv(
                $dec,
                '16',
                0
            );
        }

        return $hex ?: '0';
    }
}
