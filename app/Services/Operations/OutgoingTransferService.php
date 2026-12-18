<?php

namespace App\Services\Operations;

use App\Models\Wallet;
use App\Models\MerchantWallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Durable, fail-closed submission journal. No automatic retry of broadcasts. */
class OutgoingTransferService
{
    public function submit(string $id, int $userId, string $walletType, int $walletId,
        string $network, string $asset, string $recipient, string $amount, callable $broadcast, string $securityAnswer = ''): array
    {
        if (!Str::isUuid($id) || !in_array($walletType, ['wallet', 'merchant_wallet'], true)) {
            throw new RuntimeException('Invalid operation identity.');
        }
        $asset = strtoupper($asset);
        $allowed = ['tron' => ['TRX','USDT'], 'ethereum' => ['ETH','USDT','USDC']];
        if (!in_array($asset, $allowed[$network] ?? [], true)) {
            throw new RuntimeException('Unsupported asset.');
        }
        $decimals = $asset === 'ETH' ? 18 : 6;
        if (!preg_match('/^[0-9]{1,18}(?:\.[0-9]{1,'.$decimals.'})?$/D', $amount) || !preg_match('/[1-9]/', $amount)) {
            throw new RuntimeException('Invalid amount.');
        }
        if ($network === 'ethereum') {
            if (!preg_match('/^0x[0-9a-fA-F]{40}$/D', $recipient) || strtolower($recipient) === '0x'.str_repeat('0',40)) {
                throw new RuntimeException('Invalid recipient.');
            }
            $recipient = strtolower($recipient);
        } elseif (!preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/D', $recipient)) {
            throw new RuntimeException('Invalid recipient.');
        }
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('Broadcast requires a committed journal.');
        }
        $claim = DB::transaction(function () use ($id,$userId,$walletType,$walletId,$network,$asset,$recipient,$amount) {
            $wallet = $walletType === 'wallet'
                ? Wallet::whereKey($walletId)->where('user_id',$userId)->lockForUpdate()->firstOrFail()
                : MerchantWallet::whereKey($walletId)->whereHas('merchant',fn($q)=>$q->whereIn('status',[1,2])->whereHas('users',fn($u)=>$u->where('users.id',$userId)))->lockForUpdate()->firstOrFail();
            if ($wallet->network !== $network) throw new RuntimeException('Network mismatch.');
            if (RecipientAddress::canonical($network,$wallet->number)===null || !($wallet->privateKey ?? $wallet->private_key)) throw new RuntimeException('Wallet signer unavailable.');
            $sender = $network === 'ethereum' ? strtolower($wallet->number) : $wallet->number;
            $fingerprint = hash('sha256', json_encode([$userId,$walletType,$walletId,$network,$asset,$sender,$recipient,$amount], JSON_THROW_ON_ERROR));
            $existing = DB::table('outgoing_transfer_attempts')->where('id',$id)->first();
            if ($existing) {
                if (!hash_equals($existing->request_hash,$fingerprint)) throw new RuntimeException('Operation identity conflict.');
                return false;
            }
            DB::table('outgoing_transfer_attempts')->insert([
                'id'=>$id,'user_id'=>$userId,'wallet_type'=>$walletType,'wallet_id'=>$walletId,
                'network'=>$network,'sender'=>$sender,'recipient'=>$recipient,'asset'=>$asset,'amount'=>$amount,
                'request_hash'=>$fingerprint,'status'=>'processing','active_sender'=>hash('sha256',$network.':'.$sender),
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            return [$wallet,$fingerprint];
        });
        if (!$claim) throw new RuntimeException('Operation already exists. Do not retry.');
        try {
            [$wallet,$fingerprint] = $claim;
            $balance = app(OutgoingPreflight::class)->check($network,$asset,$wallet->number,$recipient,$amount);
            app(WithdrawalAuthorization::class)->authorize($userId,$fingerprint,TransferEvidence::units($amount,$decimals),$balance,$securityAnswer);
        } catch (\Throwable $e) {
            DB::table('outgoing_transfer_attempts')->where('id',$id)->where('status','processing')->update(['status'=>'failed','active_sender'=>null,'updated_at'=>now()]);
            if ($e instanceof WithdrawalChallengeRequired) throw $e;
            throw new RuntimeException('Preflight rejected: check balance, fee and network availability. No broadcast attempted.');
        }
        try {
            $response = $broadcast($wallet);
            $hash = $response['data']['hash'] ?? $response['data']['txHash'] ?? $response['data']['txid'] ?? $response['hash'] ?? $response['txHash'] ?? $response['txid'] ?? null;
            $valid = is_string($hash) && preg_match($network === 'ethereum' ? '/^0x[a-fA-F0-9]{64}$/D' : '/^[a-fA-F0-9]{64}$/D', $hash);
            if (!$valid || ($network === 'tron' && ($response['code'] ?? null) !== 'SUCCESS')) throw new RuntimeException('Uncertain broadcast result.');
            DB::table('outgoing_transfer_attempts')->where('id',$id)->where('status','processing')->update([
                'status'=>'submitted','tx_hash'=>strtolower($hash),'updated_at'=>now(),
            ]);
            return $response;
        } catch (\Throwable $e) {
            DB::table('outgoing_transfer_attempts')->where('id',$id)->where('status','processing')->update(['status'=>'unknown','updated_at'=>now()]);
            throw new RuntimeException('Submission uncertain. Do not retry; reconciliation required.');
        }
    }
}
