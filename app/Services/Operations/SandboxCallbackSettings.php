<?php

namespace App\Services\Operations;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class SandboxCallbackSettings
{
    /** Only ASCII HTTPS domain names and explicit paths, no credentials or URL tricks. */
    public static function validUrl(string $url): bool
    {
        if (strlen($url)>512 || preg_match('/[^\x21-\x7e]|\\\\/', $url)) return false;
        $parts=parse_url($url);
        if (!is_array($parts) || ($parts['scheme']??'')!=='https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || isset($parts['query']) || ($parts['port']??443)!==443) return false;
        $host=$parts['host']??'';
        return strlen($host)<=253
            && preg_match('/^(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,63}$/D',$host)===1
            && filter_var($url,FILTER_VALIDATE_URL)!==false;
    }

    public static function validSecret(string $secret): bool
    {
        return preg_match('/^[a-fA-F0-9]{64}$/D',$secret)===1;
    }

    public static function approved(string $url, mixed $approved): bool
    {
        return self::validUrl($url) && is_string($approved) && hash_equals($approved,$url);
    }

    public function destination(int $merchantId): ?array
    {
        $merchant=DB::table('merchants')->where('id',$merchantId)->first(['id','status','cburl']);
        if (!$merchant || !in_array((int)$merchant->status,[1,2],true)) return null;
        $saved=DB::table('sandbox_callback_settings')->where('merchant_id',$merchantId)->first();
        if ($saved) {
            // A cabinet setting never implicitly inherits a previously approved config destination.
            if (!self::approved($saved->url,config('sandbox_callbacks.approved_urls.'.$merchantId))) return null;
            $url=$saved->url;
            $secret=Crypt::decryptString($saved->encrypted_secret);
        } else {
            // Existing explicitly provisioned test destinations remain supported.
            $dest=config('sandbox_callbacks.destinations.'.$merchantId);
            $url=$dest['url']??'';
            $secret=$dest['secret']??'';
        }
        if (!is_string($url)||!self::validUrl($url)||!is_string($secret)||!self::validSecret($secret)) return null;
        // Never send sandbox events to the same configured live destination.
        foreach ([$merchant->cburl,config('merchant_callbacks.destinations.'.$merchantId.'.url')] as $live) {
            if (is_string($live) && self::sameEndpoint($url,$live)) return null;
        }
        $liveSecret=config('merchant_callbacks.destinations.'.$merchantId.'.secret');
        if (is_string($liveSecret) && hash_equals($liveSecret,$secret)) return null;
        return ['url'=>$url,'secret'=>$secret];
    }

    private static function sameEndpoint(string $a,string $b): bool
    {
        $key=static function(string $url): ?string {
            $p=parse_url($url);
            if (!is_array($p)||empty($p['host'])) return null;
            return strtolower(rtrim($p['host'],'.')).':'.($p['port']??443).rtrim($p['path']??'/','/');
        };
        return $key($a)!==null && $key($a)===$key($b);
    }
}
