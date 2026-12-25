<?php
namespace App\Services\ColdWallet;

use App\Services\Security\InternalHmac;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ColdPaymentGateway
{
    private function request(string $network,string $operation,array $payload): array
    {
        if (!in_array($network,['ethereum','tron'],true) ||
            !in_array($operation,['prepare','verify','broadcast'],true)) {
            throw new RuntimeException('Invalid cold gateway operation.');
        }
        $url=rtrim((string)config("services.$network.url"),'/');
        $secret=(string)config("services.$network.secret");
        if ($url==='' || strlen($secret)<64) throw new RuntimeException('Cold gateway unavailable.');
        $path='/cold-wallet/'.$operation;
        $body=json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        // No retries, redirects, request-body logging or raw provider errors.
        $response=Http::withHeaders(InternalHmac::sign($secret,'POST',$path,$body))
            ->acceptJson()->withoutRedirecting()->connectTimeout(10)->timeout(60)
            ->withBody($body,'application/json')->post($url.$path);
        $data=$response->json();
        if (!$response->successful() || !is_array($data) || ($data['ok']??null)!==true ||
            !is_array($data['data']??null)) throw new RuntimeException('Cold gateway request rejected.');
        return $data['data'];
    }

    public function prepare(array $intent): array {
        return $this->request($intent['network'],'prepare',$intent);
    }
    public function verify(array $intent,string $unsigned,string $signature): array {
        return $this->request($intent['network'],'verify',compact('intent','unsigned','signature'));
    }
    public function broadcast(array $intent,string $unsigned,string $signature,string $expectedHash): array {
        if (config('cold_payment.broadcast_enabled')!==true) throw new RuntimeException('Broadcast disabled.');
        return $this->request($intent['network'],'broadcast',compact('intent','unsigned','signature','expectedHash'));
    }
}
