<?php

namespace App\Services\Merchants\Payments;

use App\Services\Merchants\MerchantIntegrationSettings;
use App\Services\Operations\RecipientAddress;
use App\Services\Operations\TransferEvidence;
use App\Services\Operations\WalletBalanceSnapshot;
use App\Services\Operations\Sweep\ExactUnits;
use App\Services\Operations\Sweep\MerchantSweepWallets;
use App\Services\Operations\Fees\MerchantFeePolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * Public payment instructions only. No signing, RPC, callback or settlement.
 * Mainnet asset identities match the existing finalized ledger/scanner.
 */
final class MerchantPaymentLinks
{
    private const ASSETS = [
        'ETH'=>['ethereum','ETH',18,null,'1'],
        'USDT (erc20)'=>['ethereum','USDT',6,'0xdac17f958d2ee523a2206206994597c13d831ec7','1'],
        'USDC (erc20)'=>['ethereum','USDC',6,'0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48','1'],
        'TRX'=>['tron','TRX',6,null,'728126428'],
        'USDT (trc20)'=>['tron','USDT',6,'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','728126428'],
    ];

    public static function enabled(): bool
    {
        return config('merchant_payment_links.enabled')===true;
    }

    private static function asset(string $currency,string $network): array
    {
        $asset=self::ASSETS[$currency]??null;
        if (!$asset || $asset[0]!==$network) throw new RuntimeException('Unsupported payment asset.');
        if ($network==='ethereum' && $asset[3]!==null) {
            $configured=config('services.ethereum.tokens.'.strtolower($asset[1]));
            if (!is_string($configured) || strtolower($configured)!==$asset[3])
                throw new RuntimeException('Mainnet token identity not configured.');
        }
        return $asset;
    }

    private static function wallets(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value)>count(MerchantIntegrationSettings::WALLETS))
            throw new RuntimeException('Invalid payment wallet preferences.');
        foreach ($value as $id)
            if (!is_string($id) || !isset(MerchantIntegrationSettings::WALLETS[$id]))
                throw new RuntimeException('Invalid payment wallet preferences.');
        if (count($value)!==count(array_unique($value))) throw new RuntimeException('Invalid payment wallet preferences.');
        return $value;
    }

    /** Caller holds the merchant lock. New orders only. */
    public static function context(int $merchantId,array $deposit): array
    {
        $row=DB::table('merchant_integration_settings')->where('merchant_id',$merchantId)
            ->first(['integration_mode','payment_wallets']);
        $mode=$row->integration_mode??'h2h';
        if (!in_array($mode,['h2h','redirect'],true)) throw new RuntimeException('Invalid payment mode.');
        $selected=self::wallets(isset($row->payment_wallets)?json_decode($row->payment_wallets,true,512,JSON_THROW_ON_ERROR):[]);
        [$network,$asset,$decimals,$contract,$chain]=self::asset($deposit['currency'],$deposit['network']);
        return ['version'=>1,'mode'=>$mode,'wallets'=>$selected,'currency'=>$deposit['currency'],'network'=>$network,
            'asset'=>$asset,'decimals'=>$decimals,'contract'=>$contract,'chain_id'=>$chain];
    }

    /** Current order and credited units are authoritative; never take payment parameters from query/body. */
    public static function response(object $tx,object $request,string $currency,array $progress,bool $withQr=true): array
    {
        if (!self::enabled() || !isset($request->payment_context)) return [];
        $context=json_decode($request->payment_context,true,512,JSON_THROW_ON_ERROR);
        [$network,$asset,$decimals,$contract,$chain]=self::asset($currency,$tx->network);
        if (!is_array($context) || ($context['version']??null)!==1 || !in_array($context['mode']??null,['h2h','redirect'],true)
            || ($context['currency']??null)!==$currency || ($context['network']??null)!==$network
            || ($context['asset']??null)!==$asset || ($context['decimals']??null)!==$decimals
            || !array_key_exists('contract',$context) || $context['contract']!==$contract || ($context['chain_id']??null)!==$chain)
            throw new RuntimeException('Payment context mismatch.');
        $selected=self::wallets($context['wallets']??null);
        $address=RecipientAddress::canonical($network,$tx->wallet_to);
        if (!$address || ($network==='tron' && TransferEvidence::tronAddress($address)==='41'.str_repeat('0',40)))
            throw new RuntimeException('Invalid deposit address.');
        if ($address===MerchantFeePolicy::serviceAddress($network) || $address===$contract)
            throw new RuntimeException('Invalid deposit address.');
        $matches=MerchantSweepWallets::addressQuery('merchant_wallets',$network,$address)
            ->get(['id','merchant_id','status','merchant_transaction_id','merchant_user_id']);
        $wallet=$matches->first();
        if ($matches->count()!==1 || (int)$wallet->merchant_id!==(int)$tx->merchant_id || (int)$wallet->status!==1
            || (string)$wallet->merchant_transaction_id!==(string)$tx->merchant_system_transaction_id
            || (string)$wallet->merchant_user_id!==(string)$tx->merchant_system_user_id
            || MerchantSweepWallets::addressQuery('wallets',$network,$address)->first(['id']))
            throw new RuntimeException('Deposit wallet identity unavailable.');
        $expected=TransferEvidence::units($progress['requested_amount'],$decimals);
        $received=TransferEvidence::units($progress['received_amount'],$decimals);
        if ($expected===null || $received===null) throw new RuntimeException('Invalid deposit progress.');
        $remaining=ExactUnits::deficit($expected,$received);
        $open=(int)$tx->status===1 && in_array($progress['payment_status'],['pending','partially_paid'],true)
            && $remaining!=='0' && ($request->expires_at===null || now()->lt(Carbon::parse($request->expires_at)));
        $amount=WalletBalanceSnapshot::decimal($remaining,$decimals);
        $data=['mode'=>$context['mode'],'payable'=>$open,'network'=>$network,'chain_id'=>$chain,'asset'=>$asset,'contract'=>$contract,
            'address'=>$address,'remaining_amount'=>$amount,'remaining_units'=>$remaining,'qr_code'=>null,'payment_uri'=>null,
            'wallet_links'=>[],'unavailable_wallets'=>[]];
        if (!$open) return ['payment'=>$data];

        // Address-only is deliberate: no assumption about wallet-specific payment URI support.
        // Merchant must display network, token and remaining amount beside this QR.
        if ($withQr) {
        $svg=(string)QrCode::format('svg')->size(280)->margin(4)->errorCorrection('M')->generate($address);
        if ($svg==='' || !str_contains($svg,'<svg')) throw new RuntimeException('QR generation failed.');
        $data['qr_code']=['format'=>'svg','content_type'=>'image/svg+xml','payload_type'=>'address',
            'payload'=>$address,'data_uri'=>'data:image/svg+xml;base64,'.base64_encode($svg)];
        }

        $tail=$contract===null
            ? $address.'@'.$chain.'?value='.$remaining
            : $contract.'@'.$chain.'/transfer?address='.$address.'&uint256='.$remaining;
        if ($network==='ethereum') $data['payment_uri']='ethereum:'.$tail;

        foreach ($selected as $id) {
            $entry=match($id) {
                'metamask'=>$network==='ethereum'?['kind'=>'payment','url'=>'https://link.metamask.io/send/'.$tail]:null,
                'trust'=>['kind'=>'payment','url'=>'trust://send?'.http_build_query([
                    'asset'=>($network==='ethereum'?'c60':'c195').($contract===null?'':'_t'.$contract),
                    'address'=>$address,'amount'=>$amount,
                ],'','&',PHP_QUERY_RFC3986)],
                // TronLink direct transfer requires sender/login/callback context unavailable in H2H.
                'tronlink'=>$network==='tron'?['kind'=>'open_wallet','url'=>'tronlinkoutside://pull.activity?param='.rawurlencode(
                    json_encode(['action'=>'open','protocol'=>'TronLink','version'=>'1.0'],JSON_THROW_ON_ERROR))]:null,
                default=>null,
            };
            if ($entry===null) {
                $data['unavailable_wallets'][]=['id'=>$id,'reason'=>in_array($id,['metamask','tronlink'],true)?'unsupported_network':'adapter_not_available'];
            } else {
                $data['wallet_links'][]=['id'=>$id,'name'=>MerchantIntegrationSettings::WALLETS[$id]]+$entry;
            }
        }
        return ['payment'=>$data];
    }
}
