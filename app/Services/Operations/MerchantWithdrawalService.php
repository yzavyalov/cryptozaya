<?php
namespace App\Services\Operations;

use App\Models\Merchant;
use App\Models\Merchanttransaction;
use App\Services\Ethereum\EthereumService;
use App\Services\Tron\TronService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Http\JsonResponse;

class MerchantWithdrawalService
{
    public function withdraw(Merchant $merchant, array $data): JsonResponse
    {
        // Conversion is intentionally unavailable until exact decimal quotes are implemented.
        if (!empty($data['currency_to']) && $data['currency_to'] !== $data['currency']) {
            return response()->json(['code'=>'CONVERSION_UNAVAILABLE'], 422);
        }
        $network = CurrencyService::blockchain($data['currency']);
        $asset = CurrencyService::curencyForTronBlockchain($data['currency']);
        $currencyId = CurrencyService::tronToken($data['currency']);
        $amount = $data['amount'];
        $to = $data['address'];
        $decimals = $asset === 'ETH' ? 8 : 6; // legacy merchant ledger supports only 8 decimals
        if (!$currencyId || !in_array($asset, ['ETH','TRX','USDT','USDC'], true) ||
            !in_array($network, ['tron','ethereum'], true) ||
            !preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,'.$decimals.'})?$/D', $amount) ||
            !preg_match('/[1-9]/', $amount) ||
            ($network === 'ethereum' ? (!preg_match('/^0x[0-9a-fA-F]{40}$/D', $to) || strtolower($to)==='0x'.str_repeat('0',40)) : !preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/D', $to))) {
            return response()->json(['code'=>'INVALID_TRANSFER'], 422);
        }
        if (RecipientAddress::canonical($network,$to) === null || ($network==='tron' && $asset==='USDC')) return response()->json(['code'=>'INVALID_TRANSFER'],422);
        if ($network === 'ethereum') $to = strtolower($to);
        $amount = bcadd($amount, '0', $decimals);
        $key = hash('sha256', json_encode([$merchant->id,$data['transaction_id']], JSON_THROW_ON_ERROR));
        $fingerprint = hash('sha256', json_encode([$key,(string)$data['user_id'],$network,$asset,$to,$amount], JSON_THROW_ON_ERROR));
        if (DB::transactionLevel() !== 0) return response()->json(['code'=>'TRANSACTION_CONTEXT_INVALID'], 503);
        try {
            $claim = DB::transaction(function () use ($merchant,$data,$network,$asset,$currencyId,$amount,$to,$key,$fingerprint) {
                $owner = Merchant::whereKey($merchant->id)->lockForUpdate()->firstOrFail();
                abort_unless((int)$owner->status===2 && hash_equals((string)$owner->token,(string)$merchant->token),403);
                $existing = DB::table('outgoing_transfer_attempts')->where('merchant_request_key',$key)->first();
                if ($existing) return ['existing'=>$existing];
                if (Merchanttransaction::where('merchant_id',$owner->id)->where('type_transactions',2)->where('merchant_system_transaction_id',$data['transaction_id'])->exists()) return ['legacy'=>true];
                $wallet = $owner->withDrawWallet()->where('network',$network)->lockForUpdate()->first();
                if (!$wallet || (int)$wallet->status!==2 || !$wallet->private_key) return ['unavailable'=>true];
                \App\Services\Operations\Balances\MerchantPayoutReservations::guardWallet($wallet);
                $sender = $network === 'ethereum' ? strtolower($wallet->number) : $wallet->number;
                $id = (string) Str::uuid();
                $tx = Merchanttransaction::create(['merchant_id'=>$owner->id,'type_transactions'=>2,'status'=>6,'network'=>$network,'wallet_from'=>$sender,'wallet_to'=>$to,'merchant_system_user_id'=>$data['user_id'],'merchant_system_transaction_id'=>$data['transaction_id'],'sum'=>$amount,'currency_id'=>$currencyId]);
                DB::table('outgoing_transfer_attempts')->insert(['id'=>$id,'user_id'=>null,'source'=>'merchant_api','merchant_id'=>$owner->id,'merchant_transaction_id'=>$tx->id,'merchant_request_key'=>$key,'wallet_type'=>'merchant_wallet','wallet_id'=>$wallet->id,'network'=>$network,'sender'=>$sender,'recipient'=>$to,'asset'=>$asset,'amount'=>$amount,'request_hash'=>$fingerprint,'status'=>'processing','active_sender'=>hash('sha256',$network.':'.$sender),'created_at'=>now(),'updated_at'=>now()]);
                return ['id'=>$id,'wallet'=>$wallet];
            });
        } catch (\Throwable $e) { return response()->json(['code'=>'CLAIM_UNAVAILABLE','message'=>'Check operation status before retrying.'],409); }
        if (isset($claim['existing'])) {
            $row = $claim['existing'];
            if (!hash_equals($row->request_hash,$fingerprint)) return response()->json(['code'=>'IDEMPOTENCY_CONFLICT'],409);
            return $this->result($row);
        }
        if (isset($claim['legacy'])) return response()->json(['code'=>'LEGACY_OPERATION_EXISTS'],409);
        if (isset($claim['unavailable'])) return response()->json(['code'=>'WALLET_UNAVAILABLE'],422);
        $id = $claim['id'];
        try {
            app(OutgoingPreflight::class)->check($network,$asset,$claim['wallet']->number,$to,$amount);
            \App\Services\Operations\Fees\MerchantFeeLiabilities::guardLegacy($claim['wallet'],$asset,$to,$amount);
        } catch (\Throwable $e) {
            DB::transaction(function () use ($id) {
                $row=DB::table('outgoing_transfer_attempts')->where('id',$id)->lockForUpdate()->first();
                if ($row->status !== 'processing') throw new \RuntimeException('Unexpected operation state.');
                Merchanttransaction::whereKey($row->merchant_transaction_id)->where('status',6)->update(['status'=>3]);
                DB::table('outgoing_transfer_attempts')->where('id',$id)->update(['status'=>'failed','active_sender'=>null,'updated_at'=>now()]);
            });
            return $this->result(DB::table('outgoing_transfer_attempts')->where('id',$id)->first());
        }
        try {
            $service = $network === 'ethereum' ? app(EthereumService::class) : app(TronService::class);
            $response = $service->send($asset,$claim['wallet']->private_key,$to,$amount,$claim['wallet']->number);
            $hash = $response['data']['hash'] ?? $response['data']['txHash'] ?? $response['data']['txid'] ?? $response['hash'] ?? $response['txHash'] ?? $response['txid'] ?? null;
            if (!is_string($hash) || !preg_match($network==='ethereum'?'/^0x[a-fA-F0-9]{64}$/D':'/^[a-fA-F0-9]{64}$/D',$hash) || ($network==='tron' && ($response['code']??null)!=='SUCCESS')) throw new \RuntimeException('Uncertain submission');
            DB::table('outgoing_transfer_attempts')->where('id',$id)->where('status','processing')->update(['status'=>'submitted','tx_hash'=>strtolower($hash),'updated_at'=>now()]);
        } catch (\Throwable $e) {
            DB::table('outgoing_transfer_attempts')->where('id',$id)->where('status','processing')->update(['status'=>'unknown','updated_at'=>now()]);
        }
        return $this->result(DB::table('outgoing_transfer_attempts')->where('id',$id)->first());
    }
    private function result(object $row): JsonResponse
    {
        return response()->json(['status'=>$row->status,'operation_id'=>$row->id,'txHash'=>$row->tx_hash], in_array($row->status,['confirmed','failed'],true)?200:202);
    }
}
