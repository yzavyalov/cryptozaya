<?php

namespace App\Services\Operations\Sweep;

use App\Services\EncodeService;
use App\Services\Security\InternalHmac;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** HMAC-only gateway client. No logs, retries, redirects or raw provider errors. */
class MerchantSweepGateway
{
    private function request(string $network, string $operation, #[\SensitiveParameter] array $payload): array
    {
        if (!in_array($network,['tron','ethereum'],true) || !in_array($operation,['sign','verify','broadcast'],true)) {
            throw new RuntimeException('Invalid sweep gateway operation.');
        }
        $url = rtrim((string) config("services.$network.url"),'/');
        $secret = (string) config("services.$network.secret");
        if ($url === '' || strlen($secret) < 64) throw new RuntimeException('Sweep gateway unavailable.');
        $path = '/merchant-sweep/'.$operation;
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        try {
            $response = Http::withHeaders(InternalHmac::sign($secret,'POST',$path,$body))
                ->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout($operation==='verify' ? 15 : 50)
                ->withBody($body,'application/json')->post($url.$path);
            $data = $response->json();
            if (!$response->successful() || !is_array($data) || ($data['ok']??null)!==true || !is_array($data['data']??null)) {
                throw new RuntimeException('Sweep gateway rejected.');
            }
            return $data['data'];
        } catch (\Throwable) {
            // HTTP client exceptions may contain a request body. Do not retain them.
            throw new RuntimeException('Sweep gateway unavailable.');
        }
    }

    public function sign(array $intent, #[\SensitiveParameter] string $key): array
    {
        return $this->request($intent['network'],'sign',['intent'=>$intent,'encrypted_private_key'=>EncodeService::decrypte($key)]);
    }

    public function verify(array $intent, string $unsigned, #[\SensitiveParameter] string $signature): array
    {
        return $this->request($intent['network'],'verify',compact('intent','unsigned','signature'));
    }

    public function broadcast(array $intent, string $unsigned, #[\SensitiveParameter] string $signature, string $expectedHash): array
    {
        if (config('merchant_processing.sweep_broadcast') !== true) throw new RuntimeException('Sweep broadcast disabled.');
        return $this->request($intent['network'],'broadcast',compact('intent','unsigned','signature','expectedHash'));
    }
    public function broadcastFee(array $intent, string $unsigned, #[\SensitiveParameter] string $signature, string $expectedHash): array
    {
        if (config('merchant_processing.fee_broadcast') !== true) throw new RuntimeException('Fee broadcast disabled.');
        return $this->request($intent['network'],'broadcast',compact('intent','unsigned','signature','expectedHash'));
    }
    public function broadcastFunding(array $intent, string $unsigned, #[\SensitiveParameter] string $signature, string $expectedHash): array
    {
        if (config('merchant_processing.funding_broadcast') !== true) throw new RuntimeException('Funding broadcast disabled.');
        return $this->request($intent['network'],'broadcast',compact('intent','unsigned','signature','expectedHash'));
    }
    public function broadcastPayout(array $intent, string $unsigned, #[\SensitiveParameter] string $signature, string $expectedHash): array
    {
        if (!\App\Services\Operations\Payouts\MerchantPayoutPolicy::broadcastEnabled()) throw new RuntimeException('Payout broadcast disabled.');
        return $this->request($intent['network'],'broadcast',compact('intent','unsigned','signature','expectedHash'));
    }
}
