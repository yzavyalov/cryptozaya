<?php

namespace App\Services\Merchants;

use App\Models\MerchantWallet;
use App\Services\EncodeService;
use App\Services\Ethereum\EthereumService;
use App\Services\Tron\TronService;
use App\Services\Operations\RecipientAddress;
use App\Services\Operations\TransferEvidence;
use App\Services\Operations\Fees\MerchantFeePolicy;
use App\Services\Operations\Sweep\MerchantSweepWallets;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Wallet creation only; no signing or transfer calls. One owned wallet per role/network. */
final class MerchantWalletProvisioning
{
    public function create(int $actor,int $merchant,string $network,int $role): int
    {
        if (!in_array($network,['tron','ethereum'],true) || !in_array($role,[2,3],true)) throw new RuntimeException('Invalid wallet role.');
        return DB::transaction(function () use ($actor,$merchant,$network,$role) {
            $owner=DB::table('merchants')->where('id',$merchant)->lockForUpdate()->first(['id','status']);
            MerchantFinanceAccess::assertLocked($actor,$merchant);
            if (!$owner || !in_array((int)$owner->status,[1,2],true)) throw new RuntimeException('Merchant unavailable.');
            $existing=DB::table('merchant_wallets')->where('merchant_id',$merchant)->where('network',$network)->where('status',$role)
                ->lockForUpdate()->get(['id','network','number','status']);
            if ($existing->count()>1) throw new RuntimeException('Wallet identity ambiguous.');
            if ($existing->count()===1) {
                $row=$existing->first();
                $address=MerchantSweepWallets::uniqueAddress($row);
                if (!$address || $address===MerchantFeePolicy::serviceAddress($network) ||
                    !DB::table('merchant_wallets')->where('id',$row->id)->whereNotNull('private_key')->where('private_key','<>','')->exists())
                    throw new RuntimeException('Wallet identity ambiguous.');
                return (int)$existing->first()->id;
            }
            if (!is_string(config('wallet_crypto.key')) || trim(config('wallet_crypto.key'))==='') throw new RuntimeException('Wallet encryption unavailable.');
            $raw=$network==='ethereum'?app(EthereumService::class)->createWallet():app(TronService::class)->createWallet();
            $w=$raw['data']??$raw;
            if (!is_array($w) || !is_string($w['address']??null) || !is_string($w['hex']??null) || !is_string($w['publicKey']??null))
                throw new RuntimeException('Invalid wallet response.');
            $address=RecipientAddress::canonical($network,$w['address']);
            $hex=$network==='tron'?TransferEvidence::tronAddress($address??''):($address===null?null:strtolower($address));
            if (!$address || !$hex || strtolower($w['hex'])!==$hex
                || !preg_match('/^(?:0x)?[0-9a-f]{130}$/iD',$w['publicKey'])
                || ($network==='tron' && $hex==='41'.str_repeat('0',40))
                || $address===MerchantFeePolicy::serviceAddress($network))
                throw new RuntimeException('Invalid wallet identity.');
            $envelope=$w['encrypted_private_key']??null;
            if (!is_array($envelope) || !preg_match('/^[0-9a-f]{24}$/iD',is_string($envelope['iv']??null)?$envelope['iv']:'')
                || !preg_match('/^[0-9a-f]{32}$/iD',is_string($envelope['tag']??null)?$envelope['tag']:'')
                || !preg_match('/^(?:[0-9a-f]{128}|[0-9a-f]{132})$/iD',is_string($envelope['content']??null)?$envelope['content']:''))
                throw new RuntimeException('Invalid wallet envelope.');
            foreach (['wallets','merchant_wallets'] as $table)
                if (MerchantSweepWallets::addressQuery($table,$network,$address)->lockForUpdate()->first(['id'])) throw new RuntimeException('Wallet address collision.');
            return (int)MerchantWallet::create(['merchant_id'=>$merchant,'merchant_user_id'=>null,'merchant_transaction_id'=>null,
                'status'=>$role,'network'=>$network,'number'=>$address,'hex'=>$w['hex'],'public_key'=>$w['publicKey'],
                'private_key'=>EncodeService::encrypte(json_encode(array_intersect_key($envelope,array_flip(['iv','tag','content'])),JSON_THROW_ON_ERROR))])->id;
        });
    }
}
