<?php

namespace App\Services;

class EncodeService
{
    private static function secret(): string
    {
        $key = config('wallet_crypto.key');
        if (!is_string($key) || trim($key) === '') {
            throw new \RuntimeException('Wallet encryption key is missing');
        }
        return $key;
    }

    public static function encrypte(#[\SensitiveParameter] string $string): string
    {
        $key = hash_hkdf('sha256', self::secret(), 32, 'cryptozaya:wallet-envelope:v2');
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($string, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'cryptozaya:v2', 16);
        if ($cipher === false) throw new \RuntimeException('Wallet encryption failed');
        return 'v2:' . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypte(#[\SensitiveParameter] string $encoded): string
    {
        $secret = self::secret();
        if (str_starts_with($encoded, 'v2:')) {
            $data = base64_decode(substr($encoded, 3), true);
            if ($data === false || strlen($data) < 28) throw new \RuntimeException('Invalid wallet envelope');
            $key = hash_hkdf('sha256', $secret, 32, 'cryptozaya:wallet-envelope:v2');
            $plain = openssl_decrypt(substr($data, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($data, 0, 12), substr($data, 12, 16), 'cryptozaya:v2');
        } else {
            $data = base64_decode($encoded, true);
            if ($data === false || strlen($data) < 32 || (strlen($data) - 16) % 16 !== 0) throw new \RuntimeException('Invalid legacy wallet envelope');
            $plain = openssl_decrypt(substr($data, 16), 'aes-256-cbc', substr(hash('sha256', $secret), 0, 32), OPENSSL_RAW_DATA, substr($data, 0, 16));
        }
        if ($plain === false) throw new \RuntimeException('Wallet decryption failed');
        return $plain;
    }
}
