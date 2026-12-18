<?php

namespace App\Services\Tron;

use App\Exceptions\TronSendMoneyException;
use App\Services\EncodeService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TronService
{
    const BASE = 'https://api.trongrid.io';

    // TRC20 контракты Mainnet
    protected $tokens = [
        'USDT' => 'TXLAQ63Xg1NAzckPwKHvzw7CSEmLMEqcdj',
        'USDC' => 'TCFLL5dx5ZJdKnWuesXxi1VPwjLVmWZZy9',
        'TRX'  => null, // нативный токен TRX
    ];

    protected function requestNode(string $method, string $path, string $body = ''): array
    {
        $url = rtrim((string) config('services.tron.url'), '/');
        if ($url === '') throw new \RuntimeException('TRON service URL missing');
        $headers = \App\Services\Security\InternalHmac::sign((string) config('services.tron.secret'), $method, $path, $body);
        $request = Http::withHeaders($headers)->withoutRedirecting()->connectTimeout(10)->timeout(60);
        $response = $method === 'POST'
            ? $request->withBody($body, 'application/json')->post($url . $path)
            : $request->get($url . $path);
        $data = $response->json();
        if (!$response->successful() || !is_array($data) || ($data['success'] ?? true) === false) {
            throw new TronSendMoneyException('Blockchain service request failed', 'NODE_REQUEST_FAILED');
        }
        return $data;
    }

    protected function postToNode(string $path, array $body = [])
    {
        return $this->requestNode('POST', $path, json_encode((object) $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    protected function getFromNode(string $path)
    {
        return $this->requestNode('GET', $path);
    }

    // ----------------- Wallet -----------------

    public function createWallet()
    {
        return $this->getFromNode('/wallet/create');
    }

    public function exactBalance(string $asset, string $address): string
    {
        if (!in_array($asset, ['TRX', 'USDT'], true) || !\App\Services\Operations\TransferEvidence::tronAddress($address)) {
            throw new \InvalidArgumentException('Invalid balance request');
        }
        $data = $this->getFromNode('/exact-balance/'.$asset.'/'.$address);
        return \App\Services\Operations\OutgoingPreflight::integer($data['units'] ?? null);
    }

    public function getAllBalances(string $address)
    {
        return $this->getFromNode("/wallet/{$address}/balances");
    }

    public function getTRXBalance(string $address)
    {
        return $this->getFromNode("/balance/trx/{$address}");
    }

    public function getTokenBalance(string $token, string $address)
    {
        $token = strtoupper($token);
        if (!isset($this->tokens[$token])) throw new \Exception("Unknown token {$token}");

        return $this->getFromNode("/balance/{$token}/{$address}");
    }

    // ----------------- Transactions -----------------

    public function estimateTRC20Fee(string $token, string $from, string $to, float $amount)
    {
        $token = strtoupper($token);

        if (!array_key_exists($token, $this->tokens)) {
            throw new \Exception("Unknown token {$token}");
        }

        return $this->postToNode('/estimate-fee', [
            'token' => $token,
            'from' => $from,
            'to' => $to,
            'amount' => $amount
        ]);
    }

    public function preflight(string $asset, string $from, string $to, string $amount): array
    {
        return $this->postToNode('/preflight', compact('asset','from','to','amount'));
    }

    public function send($asset,$privateKey,$to,$amount,string $sender)
    {
        $asset = strtoupper($asset);
        \App\Services\Operations\TransferForm::validate('tron',$asset,$amount,$to);
        if (!\App\Services\Operations\RecipientAddress::canonical('tron',$sender)) throw new \RuntimeException('Invalid sender');

        $decodedKey = EncodeService::decrypte($privateKey);
        // TRX — нативная монета
        if ($asset === 'TRX') {
            return $this->postToNode('/send/trx', [
                'privateKey' => $decodedKey,
                'expected_sender' => $sender,
                'to' => $to,
                'amount' => $amount
            ]);
        }

        // TRC20 токены
        if (!isset($this->tokens[$asset])) {
            throw new TronSendMoneyException(
                "Unknown token {$asset}",
                'UNKNOWN_TOKEN'
            );
        }

        return $this->postToNode("/send/{$asset}", [
            'privateKey' => $decodedKey,
            'expected_sender' => $sender,
            'to' => $to,
            'amount' => $amount
        ]);
    }


    // ----------------- Transactions History -----------------

    public function getTRC20Transactions(string $address, string $token = 'USDT')
    {
        $contract = $this->tokens[strtoupper($token)] ?? null;
        if (!$contract) throw new \Exception("Unknown token {$token}");

        $url = self::BASE."/v1/accounts/{$address}/transactions/trc20?limit=200&contract_address={$contract}";
        return Http::get($url)->json();
    }

    public function getTRXTransactions(string $address)
    {
        $url = self::BASE."/v1/accounts/{$address}/transactions?limit=200";
        return Http::get($url)->json();
    }


    protected function getTransactionInfo(string $txId): ?array
    {
        $response = Http::withHeaders([
            'TRON-PRO-API-KEY' => env('TRON_GRID_KEY'),
        ])->get('https://api.trongrid.io/wallet/gettransactioninfobyid', [
            'value' => $txId
        ]);

        // Проверка успешности запроса
        if (!$response->successful()) {
            return null;
        }

        return $response->json();
    }



    public function waitForTrxConfirmation(string $txId, int $timeout = 60): bool
    {
        $startedAt = time();
        $attempt = 0;
        $sleepSeconds = 2;

        while ((time() - $startedAt) < $timeout) {
            $attempt++;

            try {
                $tx = $this->getTransactionInfo($txId);

                Log::info('Checking TRX confirmation', [
                    'txid' => $txId,
                    'attempt' => $attempt,
                    'elapsed_seconds' => time() - $startedAt,
                    'response' => $tx,
                ]);

                if (!empty($tx)) {
                    $receiptResult = data_get($tx, 'receipt.result');
                    $result = data_get($tx, 'result');

                    if ($receiptResult === 'SUCCESS' || $result === 'SUCCESS') {
                        Log::info('TRX confirmed', [
                            'txid' => $txId,
                            'attempt' => $attempt,
                            'elapsed_seconds' => time() - $startedAt,
                        ]);

                        return true;
                    }

                    if ($receiptResult === 'FAILED' || $result === 'FAILED') {
                        Log::warning('TRX failed', [
                            'txid' => $txId,
                            'attempt' => $attempt,
                            'elapsed_seconds' => time() - $startedAt,
                            'response' => $tx,
                        ]);

                        return false;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Error while checking TRX confirmation', [
                    'txid' => $txId,
                    'attempt' => $attempt,
                    'elapsed_seconds' => time() - $startedAt,
                    'error' => $e->getMessage(),
                ]);
            }

            sleep($sleepSeconds);
        }

        Log::warning('TRX confirmation timeout reached', [
            'txid' => $txId,
            'timeout_seconds' => $timeout,
        ]);

        return false;
    }



    protected function getAccount(string $address): ?array
    {
        $response = Http::withHeaders([
            'TRON-PRO-API-KEY' => env('TRON_GRID_KEY'),
        ])->get('https://api.trongrid.io/wallet/getaccount', [
            'address' => $address,
            'visible' => true,
        ]);

        if (!$response->successful()) {
            return null;
        }

        return $response->json();
    }

    public function isAccountActivated(string $address): bool
    {
        $account = $this->getAccount($address);

        return !empty($account['address']);
    }

}
