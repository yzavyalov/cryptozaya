<?php
namespace App\Services\Operations;

use App\Models\Merchant;
use App\Services\Operations\Payouts\MerchantPayoutRequests;
use Illuminate\Support\Facades\DB;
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
        try { TransferForm::validate($network,$asset,$amount,$to); }
        catch (\InvalidArgumentException) { return response()->json(['code'=>'INVALID_TRANSFER'],422); }
        $amount = bcadd($amount, '0', $decimals);
        $key = hash('sha256', json_encode([(int)$merchant->id,$data['transaction_id']], JSON_THROW_ON_ERROR));
        $fingerprint = hash('sha256', json_encode([$key,(string)$data['user_id'],$network,$asset,$to,$amount], JSON_THROW_ON_ERROR));
        if (DB::transactionLevel() !== 0) return response()->json(['code'=>'TRANSACTION_CONTEXT_INVALID'], 503);
        try {
            return DB::transaction(function () use ($merchant,$data,$network,$asset,$currencyId,$amount,$to,$key,$fingerprint) {
                $owner=Merchant::whereKey($merchant->id)->lockForUpdate()->firstOrFail();
                if ((int)$owner->status!==2 || !hash_equals((string)$owner->token,(string)$merchant->token))
                    return response()->json(['code'=>'MERCHANT_INACTIVE'],403);
                return app(MerchantPayoutRequests::class)->acceptLocked($owner,$data,$network,$asset,$currencyId,$amount,$to,$key,$fingerprint);
            },3);
        } catch (\Throwable) {
            return response()->json(['code'=>'CLAIM_UNAVAILABLE','message'=>'Check operation status or repeat the same transaction ID.'],409);
        }
    }
}
