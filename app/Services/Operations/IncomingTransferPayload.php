<?php
namespace App\Services\Operations;

use InvalidArgumentException;

/** Normalize untrusted observations, not proof of settlement. */
final class IncomingTransferPayload
{
    public static function normalize(string $network, array $data, array $tokens): array
    {
        $fail = static function (): never { throw new InvalidArgumentException('Invalid incoming transfer observation'); };
        if (!in_array($network, ['tron','ethereum'], true)) $fail();
        $hash = static function ($value) use ($fail): string {
            if (!is_string($value) || !preg_match('/^(?:0x)?[0-9a-fA-F]{64}$/D', $value)) $fail();
            return strtolower(preg_replace('/^0x/', '', $value));
        };
        $address = static function ($value) use ($network,$fail): string {
            if (!is_string($value)) $fail();
            if ($network === 'ethereum') {
                if (!preg_match('/^0x[0-9a-fA-F]{40}$/D', $value)) $fail();
                return strtolower($value);
            }
            if (strlen($value)!==34 || !TransferEvidence::tronAddress($value)) $fail();
            return $value;
        };
        $asset = $data['type'] ?? null;
        $native = $network === 'tron' ? 'TRX' : 'ETH';
        if (!in_array($asset, [$native,'USDT','USDC'], true)) $fail();
        $token = null;
        if ($asset === $native) {
            if (($data['event_index'] ?? null)!==0 || ($data['token_address'] ?? null)!==null) $fail();
            $event = 'native:0';
        } else {
            $index = $data['event_index'] ?? null;
            if (!is_int($index) || $index<0 || $index>2147483647) $fail();
            $token = $address($data['token_address'] ?? null);
            if (!isset($tokens[$asset]) || $token!==$address($tokens[$asset])) $fail();
            $event = 'log:'.$index;
        }
        $decimals = $asset==='ETH' ? 18 : 6;
        $amount = $data['amount'] ?? null;
        if (!is_string($amount) || strlen($amount)>100) $fail();
        $units = TransferEvidence::units($amount,$decimals);
        if ($units===null || $units==='0' || strlen(TransferEvidence::decimalHex($units))>64) $fail();
        $block = $data['block'] ?? null;
        if (!is_int($block) || $block<1) $fail();
        $row = ['network'=>$network,'tx_hash'=>$hash($data['txid']??null),'event_key'=>$event,
            'block_hash'=>$hash($data['block_hash']??null),'block_number'=>$block,'asset'=>$asset,
            'token_address'=>$token,'sender'=>$address($data['from']??null),'recipient'=>$address($data['to']??null),
            'amount_units'=>$units,'decimals'=>$decimals];
        $row['payload_hash']=hash('sha256',json_encode($row,JSON_THROW_ON_ERROR));
        return $row;
    }
}
