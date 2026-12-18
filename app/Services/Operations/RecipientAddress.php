<?php
namespace App\Services\Operations;
final class RecipientAddress {
    public static function canonical(string $network, string $address): ?string {
        return match ($network) {
            'ethereum' => preg_match('/^0x[0-9a-fA-F]{40}$/D',$address) && strtolower($address)!=='0x'.str_repeat('0',40) ? strtolower($address) : null,
            'tron' => TransferEvidence::tronAddress($address) !== null ? $address : null,
            default => null,
        };
    }
    public static function key(string $network,string $address): string {
        $canonical=self::canonical($network,$address);
        if ($canonical===null) throw new \InvalidArgumentException('Invalid recipient');
        return hash('sha256',$network.':'.$canonical);
    }
}
