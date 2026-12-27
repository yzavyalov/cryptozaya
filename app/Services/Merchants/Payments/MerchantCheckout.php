<?php

namespace App\Services\Merchants\Payments;

use App\Services\Operations\CurrencyService;
use App\Services\Operations\MerchantDepositProgress;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Isolated read-only checkout capability. Token is unrelated to the API token. */
final class MerchantCheckout
{
    public static function enabled(): bool
    {
        return MerchantPaymentLinks::enabled() && config('merchant_checkout.enabled')===true;
    }

    private static function httpsUrl(mixed $url,bool $origin=false): ?string
    {
        if (!is_string($url) || strlen($url)>512 || !str_starts_with($url,'https://') ||
            preg_match('/[\x00-\x20\x7f\\\\]/',$url) || !filter_var($url,FILTER_VALIDATE_URL)) return null;
        $parts=parse_url($url);
        $host=$parts['host']??'';
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || (isset($parts['port']) && $parts['port']!==443)
            || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD',$host)
            || filter_var($host,FILTER_VALIDATE_IP)) return null;
        if ($origin && (isset($parts['query']) || !in_array($parts['path']??'',['','/'],true))) return null;
        return $origin?rtrim($url,'/'):$url;
    }

    private static function base(): string
    {
        return self::httpsUrl(config('merchant_checkout.base_url'),true)??throw new RuntimeException('Checkout origin unavailable.');
    }

    public static function returnUrl(int $merchant): ?string
    {
        $url=config('merchant_checkout.return_urls.'.$merchant);
        return self::httpsUrl($url);
    }

    /** Before key generation; caller holds merchant lock. */
    public static function prepare(int $merchant,array $context): array
    {
        self::base();
        self::accessMinutes();
        $context['return_url']=self::returnUrl($merchant);
        return $context;
    }

    private static function accessMinutes(): int
    {
        $minutes=config('merchant_checkout.access_minutes',20160);
        if (!is_int($minutes) || $minutes<1 || $minutes>43200) throw new RuntimeException('Invalid checkout access lifetime.');
        return $minutes;
    }

    /** Bind encrypted recoverable token to immutable order and merchant; persist with order. */
    public static function issue(int $merchant,int $order): array
    {
        self::base();
        $minutes=self::accessMinutes();
        $token=bin2hex(random_bytes(32));
        return ['checkout_token_hash'=>hash('sha256',$token),'checkout_token_cipher'=>Crypt::encryptString(json_encode([
            'merchant'=>$merchant,'order'=>$order,'token'=>$token,
        ],JSON_THROW_ON_ERROR)), 'checkout_access_until'=>now()->addMinutes($minutes)];
    }

    /** Authenticated API only; no QR or wallet links returned for redirect orders. */
    public static function api(object $tx,object $request,string $currency,array $progress): array
    {
        if (!MerchantPaymentLinks::enabled()) return [];
        $context=isset($request->payment_context)?json_decode($request->payment_context,true,512,JSON_THROW_ON_ERROR):null;
        if (($context['mode']??null)!=='redirect') return MerchantPaymentLinks::response($tx,$request,$currency,$progress);
        $out=['integration_mode'=>'redirect','checkout_url'=>null,'checkout_access_until'=>isset($request->checkout_access_until)?
            Carbon::parse($request->checkout_access_until)->utc()->toIso8601String():null];
        if (!self::enabled() || !$out['checkout_access_until'] || now()->gte(Carbon::parse($request->checkout_access_until))) return $out;
        // Recheck identity and amount; do not generate QR in authenticated API response.
        MerchantPaymentLinks::response($tx,$request,$currency,$progress,false);
        $data=json_decode(Crypt::decryptString($request->checkout_token_cipher),true,512,JSON_THROW_ON_ERROR);
        $token=$data['token']??null;
        if (($data['merchant']??null)!==(int)$tx->merchant_id || ($data['order']??null)!==(int)$tx->id
            || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)
            || !is_string($request->checkout_token_hash) || !hash_equals($request->checkout_token_hash,hash('sha256',$token)))
            throw new RuntimeException('Checkout identity unavailable.');
        $out['checkout_url']=self::base().'/pay/'.$token;
        return $out;
    }

    /** No new order, key generation, balances, callbacks, or transfer. Public allowlist projection. */
    public static function read(string $token,bool $qr): ?array
    {
        if (!self::enabled() || !preg_match('/^[a-f0-9]{64}$/D',$token)) return null;
        self::base();
        return DB::transaction(function() use ($token,$qr){
            $request=DB::table('merchant_deposit_requests')->where('checkout_token_hash',hash('sha256',$token))->first();
            if (!$request || !$request->checkout_access_until || now()->gte(Carbon::parse($request->checkout_access_until))) return null;
            $merchant=DB::table('merchants')->where('id',$request->merchant_id)->first(['id','status']);
            if (!$merchant || (int)$merchant->status!==2) return null;
            $tx=DB::table('merchant_transactions')->where('id',$request->merchant_transaction_id)->where('merchant_id',$merchant->id)
                ->where('type_transactions',1)->lockForUpdate()->first();
            if (!$tx) return null;
            $context=json_decode($request->payment_context,true,512,JSON_THROW_ON_ERROR);
            if (($context['mode']??null)!=='redirect') return null;
            // Do not trust a modified mapping even when the public hash matches.
            $bound=json_decode(Crypt::decryptString($request->checkout_token_cipher),true,512,JSON_THROW_ON_ERROR);
            if (($bound['merchant']??null)!==(int)$merchant->id || ($bound['order']??null)!==(int)$tx->id
                || !is_string($bound['token']??null) || !hash_equals($bound['token'],$token)) return null;
            $currency=DB::table('currencies')->where('id',$tx->currency_id)->where('network',$tx->network)->value('name');
            if (!$currency) throw new RuntimeException('Currency unavailable.');
            $asset=CurrencyService::curencyForTronBlockchain($currency);
            $progress=MerchantDepositProgress::response(MerchantDepositProgress::units($tx,$asset,$request->expires_at));
            if (!in_array((int)$tx->status,[1,2],true) || ((int)$tx->status===2)!==in_array($progress['payment_status'],['paid','overpaid'],true))
                $progress['payment_status']='review_required';
            $p=MerchantPaymentLinks::response($tx,$request,$currency,$progress,$qr)['payment'];
            // A return destination must remain approved now as well as being captured on creation.
            $return=self::httpsUrl($context['return_url']??null);
            if ($return!==self::returnUrl((int)$merchant->id)) $return=null;
            $state=['payment_status'=>$progress['payment_status'],'payable'=>$p['payable'],
                'currency'=>$currency,'network'=>$p['network'],'requested_amount'=>$progress['requested_amount'],
                'received_amount'=>$progress['received_amount'],'remaining_amount'=>$p['remaining_amount'],
                'expires_at'=>$progress['expires_at'],'return_url'=>$return];
            // Exclude QR from revision so the page and poll agree.
            $state['revision']=hash('sha256',json_encode($state+['address'=>$p['address'],'links'=>$p['wallet_links']],JSON_THROW_ON_ERROR));
            if ($qr) $state['payment']=$p;
            else unset($state['return_url']);
            return $state;
        },3);
    }
}
