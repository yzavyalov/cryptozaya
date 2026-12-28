<?php

namespace App\Services\Merchants\Payments;

use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\Sweep\ExactUnits;
use App\Services\Operations\TransferEvidence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Simulation only: no dependencies on live payment, wallet, signing or ledger services. */
final class MerchantSandboxCheckout
{
    private static function base(): ?string
    {
        $base = config('merchant_sandbox_checkout.base_url');
        if (config('merchant_sandbox_checkout.enabled') !== true || !is_string($base)
            || strlen($base)>512 || !filter_var($base,FILTER_VALIDATE_URL)
            || preg_match('/[\x00-\x20\x7f\\\\]/',$base)) return null;
        $p = parse_url($base);
        if (!is_array($p) || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) return null;
        $host = strtolower($p['host']??'');
        $local = in_array($host,['localhost','127.0.0.1','[::1]'],true);
        if (!$local && (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$host)
            || filter_var($host,FILTER_VALIDATE_IP))) return null;
        if (($p['scheme']??'')!=='https' && (!$local || ($p['scheme']??'')!=='http')) return null;
        if (!$local && isset($p['port']) && $p['port']!==443) return null;
        $path=$p['path']??'';
        if (!preg_match('~^(?:/[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*)*/?$~D',$path)) return null;
        return rtrim($base,'/');
    }

    public static function enabled(): bool
    {
        $key=config('app.key');
        $minutes=config('merchant_sandbox_checkout.access_minutes');
        return self::base()!==null && is_string($key) && strlen($key)>=32
            && is_int($minutes) && $minutes>=1 && $minutes<=43200;
    }

    public static function isRedirect(object $row): bool
    {
        return $row->type==='deposit' && ($row->integration_mode??null)==='redirect';
    }

    private static function token(object $row): string
    {
        return hash_hmac('sha256','crypto-zaya:sandbox-checkout:v1:'.$row->merchant_id.':'.$row->id,config('app.key'));
    }

    private static function expires(object $row): Carbon
    {
        return Carbon::parse($row->created_at)->addMinutes(config('merchant_sandbox_checkout.access_minutes'));
    }

    public static function url(object $row): ?string
    {
        if (!self::isRedirect($row) || !self::enabled() || now()->gte(self::expires($row))) return null;
        return self::base().'/sandbox-pay/'.$row->id.'/'.self::token($row);
    }

    private static function decimals(object $row): int { return $row->currency==='ETH'?8:6; }

    private static function amount(string $units,int $decimals): string
    {
        $units=OutgoingPreflight::integer($units);
        $padded=str_pad($units,$decimals+1,'0',STR_PAD_LEFT);
        $fraction=rtrim(substr($padded,-$decimals),'0');
        return substr($padded,0,-$decimals).($fraction===''?'':'.'.$fraction);
    }

    public static function expected(object $row): string
    {
        $units=$row->requested_units??null;
        if (!is_string($units) || !preg_match('/^[1-9][0-9]{0,15}$/D',$units)) throw new RuntimeException('Invalid sandbox amount');
        return $units;
    }

    /** Cumulative units, not an instruction to transfer funds. */
    public static function parse(object $row,mixed $amount): ?string
    {
        $decimals=self::decimals($row);
        if (!is_string($amount) || !preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,'.$decimals.'})?$/D',$amount)) return null;
        $units=TransferEvidence::units($amount,$decimals);
        return $units==='0'?null:$units;
    }

    public static function progress(object $row): array
    {
        $expected=self::expected($row);
        $received=OutgoingPreflight::integer($row->received_units??'0');
        $decimals=self::decimals($row);
        $state=match(true) {
            $row->status==='cancelled'=>'cancelled',
            $received==='0'=>'pending',
            !OutgoingPreflight::sufficient($received,$expected)=>'partially_paid',
            $received===$expected=>'paid',
            default=>'overpaid',
        };
        if (!in_array($row->status,['created','successful','cancelled'],true)
            || ($row->status!=='cancelled' && ($row->status==='successful')!==in_array($state,['paid','overpaid'],true)))
            throw new RuntimeException('Sandbox state inconsistent');
        return ['requested_amount'=>self::amount($expected,$decimals),
            'received_amount'=>self::amount($received,$decimals),'remaining_amount'=>self::amount(ExactUnits::deficit($expected,$received),$decimals),
            'payment_status'=>$state];
    }

    public static function read(string $id,string $token): ?array
    {
        if (!self::enabled() || !preg_match('/^[a-f0-9]{64}$/D',$token)) return null;
        $row=DB::table('merchant_sandbox_transactions')->where('id',$id)->first();
        if (!$row || !self::isRedirect($row) || !hash_equals(self::token($row),$token) || now()->gte(self::expires($row))) return null;
        $active=DB::table('merchants')->where('id',$row->merchant_id)->whereIn('status',[1,2])->exists();
        if (!$active) return null;
        return ['sandbox'=>true,'currency'=>$row->currency,'network'=>$row->network]+self::progress($row);
    }
}
