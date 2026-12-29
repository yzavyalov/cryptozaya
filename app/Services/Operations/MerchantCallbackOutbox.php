<?php
namespace App\Services\Operations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
final class MerchantCallbackOutbox
{
    public static function signature(string $secret,string $id,string $timestamp,string $body): string
    {
        return hash_hmac('sha256', $id."\n".$timestamp."\n".$body,$secret);
    }
    public function enqueue(object $tx,string $event,string $hash,string $amount,string $asset,int $receiptSequence=0,array $details=[]): void
    {
        if (DB::transactionLevel()<1) throw new RuntimeException('Transaction required');
        $id=(string)Str::uuid();
        $payload=json_encode(['event_id'=>$id,'event'=>$event,'id'=>$tx->id,'merchant_id'=>$tx->merchant_id,'merchant_system_transaction_id'=>$tx->merchant_system_transaction_id,'merchant_system_user_id'=>$tx->merchant_system_user_id,'network'=>$tx->network,'amount'=>$amount,'asset'=>$asset,'tx_hash'=>$hash]+$details,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        DB::table('merchant_callback_outbox')->insert(['id'=>$id,'merchant_id'=>$tx->merchant_id,'merchant_transaction_id'=>$tx->id,'event'=>$event,'payload'=>$payload,'status'=>'pending','attempts'=>0,'next_attempt_at'=>now(),'created_at'=>now(),'updated_at'=>now()]+($receiptSequence===0?[]:['receipt_sequence'=>$receiptSequence]));
    }
    public static function publicIp(string $ip): bool
    {
        return filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE)!==false;
    }
    public function deliver(string $id): bool
    {
        if (!config('merchant_callbacks.enabled')) return false;
        $row=DB::transaction(function() use($id){
            $r=DB::table('merchant_callback_outbox')->where('id',$id)->lockForUpdate()->first();
            if (!$r || $r->attempts>=10 || !in_array($r->status,['pending','retry','sending'],true) || ($r->status==='sending' ? !$r->lease_until || $r->lease_until>now()->toDateTimeString() : !$r->next_attempt_at || $r->next_attempt_at>now()->toDateTimeString())) return null;
            if (!MerchantCallbackIdentity::live($r)) {
                // Preserve payload/history. Identity conflict is terminal for automatic delivery.
                DB::table('merchant_callback_outbox')->where('id',$id)->update([
                    'status'=>'dead','next_attempt_at'=>null,'lease_until'=>null,'lease_token'=>null,
                    'http_status'=>null,'updated_at'=>now(),
                ]);
                return null;
            }
            $r->lease_token=(string)Str::uuid(); $r->attempts++;
            DB::table('merchant_callback_outbox')->where('id',$id)->update(['status'=>'sending','attempts'=>$r->attempts,'lease_token'=>$r->lease_token,'lease_until'=>now()->addMinutes(2),'updated_at'=>now()]);
            return $r;
        });
        if (!$row) return false;
        $status=null; $ok=false;
        try {
            $dest=config('merchant_callbacks.destinations.'.$row->merchant_id);
            $url=$dest['url']??''; $secret=$dest['secret']??'';
            $p=parse_url($url);
            if (!is_string($secret)||!preg_match('/^[a-fA-F0-9]{64}$/D',$secret)||!is_array($p)||($p['scheme']??'')!=='https'||isset($p['user'])||isset($p['pass'])||isset($p['fragment'])||isset($p['query'])||($p['port']??443)!==443||!preg_match('/^[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/D',$p['host']??'')) throw new RuntimeException('Invalid destination');
            $host=$p['host']; $ips=gethostbynamel($host);
            if (!$ips || !extension_loaded('curl')) throw new RuntimeException('DNS or curl unavailable');
            foreach($ips as $ip) if (!self::publicIp($ip)) throw new RuntimeException('Non-public destination');
            $ts=(string)time();
            $response=Http::connectTimeout(5)->timeout(15)->withoutRedirecting()->withOptions(['proxy'=>'','curl'=>[CURLOPT_RESOLVE=>[$host.':443:'.$ips[0]],CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS]])->withHeaders(['X-Callback-Id'=>$id,'X-Callback-Timestamp'=>$ts,'X-Callback-Signature'=>self::signature($secret,$id,$ts,$row->payload)])->withBody($row->payload,'application/json')->post($url);
            $status=$response->status(); $ok=$response->successful();
        } catch(Throwable) { /* Do not log secrets or remote response bodies. */ }
        DB::table('merchant_callback_outbox')->where('id',$id)->where('lease_token',$row->lease_token)->update(['status'=>$ok?'delivered':($row->attempts>=10?'dead':'retry'),'http_status'=>$status,'lease_token'=>null,'lease_until'=>null,'next_attempt_at'=>$ok||$row->attempts>=10?null:now()->addSeconds(min(3600,30*2**($row->attempts-1))),'updated_at'=>now()]);
        return $ok;
    }
}
