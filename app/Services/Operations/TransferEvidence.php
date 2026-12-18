<?php
namespace App\Services\Operations;

/** Exact unsigned integer comparisons, without floating point arithmetic. */
class TransferEvidence
{
    public const TOPIC = 'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    public static function units(string $amount, int $decimals): ?string
    {
        if (!preg_match('/^([0-9]+)(?:\.([0-9]+))?$/D', $amount, $m)) return null;
        $fraction = rtrim($m[2] ?? '', '0');
        if (strlen($fraction) > $decimals) return null;
        return ltrim($m[1].str_pad($fraction, $decimals, '0'), '0') ?: '0';
    }

    public static function hex(string $value): ?string
    {
        $value = strtolower(preg_replace('/^0x/i', '', $value));
        return preg_match('/^[0-9a-f]+$/D', $value) ? $value : null;
    }

    public static function decimalHex(string $value): string
    {
        $out = '0';
        foreach (str_split($value) as $digit) {
            $carry = (int)$digit; $next = '';
            foreach (array_reverse(str_split($out)) as $h) {
                $n = hexdec($h)*10+$carry;
                $next = dechex($n%16).$next; $carry = intdiv($n,16);
            }
            $out = ($carry ? dechex($carry) : '').$next;
        }
        return ltrim($out,'0') ?: '0';
    }

    public static function tronAddress(string $address): ?string
    {
        $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        $bytes = [0];
        foreach (str_split($address) as $char) {
            $carry = strpos($alphabet,$char);
            if ($carry === false) return null;
            foreach ($bytes as &$byte) { $n = $byte*58+$carry; $byte=$n%256; $carry=intdiv($n,256); }
            unset($byte);
            while ($carry) { $bytes[]=$carry%256; $carry=intdiv($carry,256); }
        }
        $raw = implode('',array_map('chr',array_reverse($bytes)));
        if (strlen($raw)!==25 || ord($raw[0])!==65) return null;
        $body=substr($raw,0,21);
        if (!hash_equals(substr(hash('sha256',hash('sha256',$body,true),true),0,4),substr($raw,21))) return null;
        return bin2hex($body);
    }

    public static function tokenLog(array $logs, string $contract, string $from, string $to, string $units): bool
    {
        if ($units==='0') return false;
        $matches=0;
        foreach ($logs as $log) {
            if (!is_array($log) || self::hex((string)($log['address']??''))!==$contract) continue;
            $topics=$log['topics']??null;
            if (!is_array($topics) || count($topics)!==3 || self::hex((string)($topics[0]??''))!==self::TOPIC) continue;
            if (self::hex((string)($topics[1]??''))!==str_pad($from,64,'0',STR_PAD_LEFT) || self::hex((string)($topics[2]??''))!==str_pad($to,64,'0',STR_PAD_LEFT)) continue;
            $data=self::hex((string)($log['data']??''));
            if ($data===null || strlen($data)!==64 || (ltrim($data,'0')?:'0')!==self::decimalHex($units)) return false;
            ++$matches;
        }
        return $matches===1;
    }
}
