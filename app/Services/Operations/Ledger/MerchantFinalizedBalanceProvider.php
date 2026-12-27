<?php

namespace App\Services\Operations\Ledger;

use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\RecipientAddress;
use App\Services\Operations\Sweep\ExactUnits;
use App\Services\Operations\TransferEvidence;
use App\Services\Security\InternalHmac;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Read-only state evidence. TRON solid-head bracketing is explicitly weaker than Ethereum hash-pinned state. */
class MerchantFinalizedBalanceProvider
{
    public function read(string $network,string $address): array
    {
        if (RecipientAddress::canonical($network,$address)!==$address) throw new RuntimeException('Invalid ledger address.');
        return match($network) {
            'ethereum'=>$this->ethereum($address),
            'tron'=>$this->tron($address),
            default=>throw new RuntimeException('Unsupported network.'),
        };
    }

    private function ethereum(string $address): array
    {
        $url=rtrim((string)config('services.ethereum.url'),'/'); $secret=(string)config('services.ethereum.secret');
        if ($url==='' || strlen($secret)<64) throw new RuntimeException('Ledger gateway unavailable.');
        $path='/merchant-ledger/finalized-balances'; $body=json_encode(['address'=>$address],JSON_THROW_ON_ERROR);
        try {
            $r=Http::withHeaders(InternalHmac::sign($secret,'POST',$path,$body))->acceptJson()->withoutRedirecting()
                ->connectTimeout(5)->timeout(50)->withBody($body,'application/json')->post($url.$path);
            $data=$r->json();
            if (!$r->successful() || ($data['ok']??null)!==true || !is_array($data['data']??null)) throw new RuntimeException('Ledger gateway unavailable.');
            return $data['data'];
        } catch (\Throwable) { throw new RuntimeException('Ledger gateway unavailable.'); }
    }

    private function solid(string $route,array $body): array
    {
        $client=Http::acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(15);
        $key=config('services.tron.grid_key');
        if (is_string($key)&&$key!=='') $client=$client->withHeaders(['TRON-PRO-API-KEY'=>$key]);
        try {
            $response=$client->post('https://api.trongrid.io/walletsolidity/'.$route,$body);
            $data=$response->json();
            if (!$response->successful() || !is_array($data) || isset($data['Error']) || isset($data['error'])) throw new RuntimeException('Solid state unavailable.');
            return $data;
        } catch (\Throwable) { throw new RuntimeException('Solid state unavailable.'); }
    }

    private function block(array $data): array
    {
        $number=$data['block_header']['raw_data']['number']??null;
        $hash=$data['blockID']??null;
        if (!is_int($number) || $number<1 || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D',$hash)
            || substr($hash,0,16)!==str_pad(dechex($number),16,'0',STR_PAD_LEFT)) throw new RuntimeException('Invalid solid block.');
        return [$number,$hash];
    }

    public static function hexUnits(string $hex): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/Di',$hex)) throw new RuntimeException('Invalid token balance.');
        $out='0';
        foreach (str_split(strtolower($hex)) as $digit) {
            for ($i=0;$i<4;++$i) $out=ExactUnits::add($out,$out);
            $out=ExactUnits::add($out,(string)hexdec($digit));
        }
        return $out;
    }

    private function tron(string $address): array
    {
        $hex=TransferEvidence::tronAddress($address);
        if (!$hex) throw new RuntimeException('Invalid TRON address.');
        [$number,$hash]=$this->block($this->solid('getnowblock',['visible'=>false]));
        $account=$this->solid('getaccount',['address'=>$hex,'visible'=>false]);
        // An empty account response is not a trusted zero.
        if (TransferEvidence::hex((string)($account['address']??''))!==$hex) throw new RuntimeException('Solid account unavailable.');
        $raw=$account['balance']??0;
        if (is_int($raw)) $raw=(string)$raw;
        $trx=OutgoingPreflight::integer($raw);
        $token=TransferEvidence::tronAddress('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t');
        $call=$this->solid('triggerconstantcontract',['owner_address'=>$hex,'contract_address'=>$token,
            'function_selector'=>'balanceOf(address)','parameter'=>str_pad(substr($hex,2),64,'0',STR_PAD_LEFT),'visible'=>false]);
        if (($call['result']['result']??null)!==true || !is_array($call['constant_result']??null) || count($call['constant_result'])!==1
            || !is_string($call['constant_result'][0]??null)) throw new RuntimeException('Solid token balance unavailable.');
        $usdt=self::hexUnits($call['constant_result'][0]);
        if ($this->block($this->solid('getnowblock',['visible'=>false]))!==[$number,$hash]) throw new RuntimeException('Solid head changed during read.');
        return ['network'=>'tron','address'=>$address,'block_number'=>$number,'block_hash'=>$hash,
            'method'=>'tron_solid_bracket','balances'=>['TRX'=>$trx,'USDT'=>$usdt]];
    }

    /** Validate even trusted provider responses. Never substitute missing values with zero. */
    public static function validate(array $proof,string $network,string $address): array
    {
        if (($proof['network']??null)!==$network || ($proof['address']??null)!==$address
            || !is_int($proof['block_number']??null) || $proof['block_number']<1 || !is_string($proof['block_hash']??null)
            || !preg_match('/^[a-f0-9]{64}$/D',$proof['block_hash'])
            || ($proof['method']??null)!==($network==='ethereum'?'ethereum_finalized_hash':'tron_solid_bracket')
            || !is_array($proof['balances']??null)) throw new RuntimeException('Invalid finalized balance evidence.');
        if ($network==='tron' && substr($proof['block_hash'],0,16)!==str_pad(dechex($proof['block_number']),16,'0',STR_PAD_LEFT)) throw new RuntimeException('Invalid solid block hash.');
        $assets=MerchantBalancePolicy::assets($network);
        if (!$assets || count($proof['balances'])!==count($assets)) throw new RuntimeException('Incomplete balance evidence.');
        $balances=[];
        foreach ($assets as $asset=>$decimals) $balances[$asset]=OutgoingPreflight::integer($proof['balances'][$asset]??null);
        $proof['balances']=$balances;
        return $proof;
    }
}
