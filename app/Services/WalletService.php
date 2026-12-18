<?php

namespace App\Services;

use App\Models\Wallet;
use App\Models\WalletBalance;
use Illuminate\Support\Facades\Auth;

class WalletService
{
    protected function checkWallet($blockchain ,$adres)
    {
        return Wallet::query()
            ->where('network',$blockchain)
            ->where('number',$adres)
            ->exists();
    }


    public function createWallet($blockchain, $address, $hex=null, $publickey = null,$privatkey = null,$userId = null)
    {
        $userId = $userId ?? Auth::id();
        if (!$userId) throw new \RuntimeException('Wallet owner required.');

        $existing = Wallet::where('network', $blockchain)
            ->where('number', $address)
            ->first();

        if ($existing)
        {
            if ((int)$existing->user_id !== (int)$userId) throw new \RuntimeException('Wallet ownership conflict.');
            return $existing;
        }

        return Wallet::create([
            'user_id' => $userId,
            'number' => $address,
            'hex' => $hex,
            'network' => $blockchain,
            'publicKey' => EncodeService::encrypte($publickey),
            'privateKey' => EncodeService::encrypte($privatkey),
        ]);
    }


    public function checkUserWallet($blockchain, $userId = null)
    {
        $userId = $userId ?? Auth::id();
        if (!$userId) throw new \RuntimeException('Wallet owner required.');

        $wallets = Wallet::where('user_id', $userId)
            ->where('network', $blockchain)
            ->get();

        return $wallets->isNotEmpty() ? $wallets : false;
    }


}
