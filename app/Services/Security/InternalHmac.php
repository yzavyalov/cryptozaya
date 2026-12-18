<?php
namespace App\Services\Security;

final class InternalHmac
{
    public static function sign(string $secret, string $method, string $target, string $body = ''): array
    {
        if (strlen($secret) < 64) {
            throw new \RuntimeException('Internal authentication unavailable');
        }
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        return [
            'X-Timestamp' => $timestamp,
            'X-Nonce' => $nonce,
            'X-Signature' => self::signature($secret, $method, $target, $timestamp, $nonce, $body),
            'Accept' => 'application/json',
        ];
    }

    public static function signature(string $secret, string $method, string $target, string $timestamp, string $nonce, string $body): string
    {
        return hash_hmac('sha256', implode("\n", [strtoupper($method), $target, $timestamp, $nonce, hash('sha256', $body)]), $secret);
    }
}
