<?php
namespace App\Services\Operations\Ledger;

use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\Sweep\ExactUnits;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class MerchantLedgerCheckpoints
{
    public function __construct(private MerchantFinalizedBalanceProvider $provider) {}

    /** Registers durable read-only work. Opening never occurs automatically. */
    public function request(int $merchantId,int $walletId,string $kind): string
    {
        if (!MerchantLedgerPolicy::enabled() || !in_array($kind,['opening','compare'],true)) throw new RuntimeException('Ledger disabled or invalid request.');
        return DB::transaction(function () use ($merchantId,$walletId,$kind) {
            $wallet=MerchantBalancePolicy::wallet($merchantId,$walletId);
            if (!$wallet) throw new RuntimeException('Wallet unavailable.');
            $existingOpening=DB::table('merchant_ledger_openings')->where('wallet_id',$walletId)->lockForUpdate()->first();
            if ($kind==='opening' && ($existingOpening || !MerchantLedgerPolicy::noPending($wallet))) throw new RuntimeException('Opening unavailable.');
            if ($kind==='compare' && (!$existingOpening || !MerchantLedgerPolicy::matches($wallet,$existingOpening))) throw new RuntimeException('Opening required.');
            $key=hash('sha256','ledger:'.$walletId);
            $old=DB::table('merchant_ledger_checkpoints')->where('active_key',$key)->lockForUpdate()->first();
            if ($old) {
                if (!MerchantLedgerPolicy::matches($wallet,$old) || $old->kind!==$kind || $old->state!=='pending') throw new RuntimeException('Checkpoint identity conflict.');
                return $old->id;
            }
            $id=(string)Str::uuid();
            DB::table('merchant_ledger_checkpoints')->insert(['id'=>$id,'merchant_id'=>$merchantId,'wallet_id'=>$walletId,'network'=>$wallet->network,
                'address'=>$wallet->address,'wallet_role'=>$wallet->status,'kind'=>$kind,'state'=>'pending','active_key'=>$key,'created_at'=>now(),'updated_at'=>now()]);
            return $id;
        },3);
    }

    private function finish(object $row,string $state,array $fields=[]): string
    {
        DB::table('merchant_ledger_checkpoints')->where('id',$row->id)->update($fields+['state'=>$state,'active_key'=>null,'updated_at'=>now()]);
        return $state==='review'?'review':'done';
    }

    public function process(string $id): string
    {
        if (!MerchantLedgerPolicy::enabled() || DB::transactionLevel()!==0) return 'retry';
        $row=DB::table('merchant_ledger_checkpoints')->where('id',$id)->first();
        if (!$row || $row->state==='review') return 'review';
        if ($row->state!=='pending') return 'done';
        $valid=DB::transaction(function () use ($row) {
            $wallet=MerchantBalancePolicy::wallet((int)$row->merchant_id,(int)$row->wallet_id);
            $current=DB::table('merchant_ledger_checkpoints')->where('id',$row->id)->lockForUpdate()->first();
            if (!$current || $current->state!=='pending') return false;
            if (!$wallet || !MerchantLedgerPolicy::matches($wallet,$row) || !MerchantLedgerPolicy::matches($wallet,$current) || $row->kind!==$current->kind) {
                $this->finish($current,'review'); return false;
            }
            return true;
        },3);
        if (!$valid) return DB::table('merchant_ledger_checkpoints')->where('id',$id)->value('state')==='review'?'review':'done';
        $started=now();
        $proof=MerchantFinalizedBalanceProvider::validate($this->provider->read($row->network,$row->address),$row->network,$row->address);
        if ($started->lt(now()->subSeconds(120))) return 'retry';
        return DB::transaction(function () use ($row,$proof,$started) {
            $wallet=MerchantBalancePolicy::wallet((int)$row->merchant_id,(int)$row->wallet_id);
            $current=DB::table('merchant_ledger_checkpoints')->where('id',$row->id)->lockForUpdate()->first();
            if (!$current || $current->state==='review') return 'review';
            if ($current->state!=='pending') return 'done';
            if (!$wallet || !MerchantLedgerPolicy::matches($wallet,$current) || !MerchantLedgerPolicy::matches($wallet,$row) || $row->kind!==$current->kind)
                return $this->finish($current,'review');
            $fields=['block_number'=>$proof['block_number'],'block_hash'=>$proof['block_hash'],'method'=>$proof['method'],
                'observed_units'=>json_encode($proof['balances'],JSON_THROW_ON_ERROR),'observed_at'=>$started];
            $previous=DB::table('merchant_ledger_checkpoints')->where('wallet_id',$wallet->id)->whereNotNull('block_number')
                ->whereIn('state',['candidate','approved','matched','mismatch'])->orderByDesc('block_number')->first();
            if ($previous && ((int)$previous->block_number>$proof['block_number']
                || ((int)$previous->block_number===$proof['block_number'] && ($previous->block_hash!==$proof['block_hash']
                    || MerchantLedgerPolicy::unitsJson($previous->observed_units,$row->network)!==$proof['balances']))))
                return $this->finish($current,'review',$fields);
            $opening=MerchantLedgerPolicy::opening($wallet);
            if ($current->kind==='opening') {
                if ($opening || DB::table('merchant_ledger_openings')->where('wallet_id',$wallet->id)->exists() || !MerchantLedgerPolicy::noPending($wallet)) return $this->finish($current,'review',$fields);
                return $this->finish($current,'candidate',$fields);
            }
            if (!$opening || $proof['block_number']<(int)$opening->block_number
                || ($proof['block_number']===(int)$opening->block_number && $proof['block_hash']!==$opening->block_hash)) return $this->finish($current,'review',$fields);
            $comparison=$this->compare($opening,$proof);
            $matched=!array_filter($comparison,fn($r)=>$r['difference_units']!=='0' || $r['ledger_negative']);
            return $this->finish($current,$matched?'matched':'mismatch',$fields+['comparison'=>json_encode($comparison,JSON_THROW_ON_ERROR)]);
        },3);
    }

    /** Explicit operator confirmation of exactly the observed candidate, not an incoming credit. */
    public function approve(int $merchantId,string $id): string
    {
        if (!MerchantLedgerPolicy::enabled()) throw new RuntimeException('Ledger disabled.');
        $seed=DB::table('merchant_ledger_checkpoints')->where('merchant_id',$merchantId)->where('id',$id)->first();
        if (!$seed) throw new RuntimeException('Opening candidate unavailable.');
        return DB::transaction(function () use ($seed,$merchantId,$id) {
            $wallet=MerchantBalancePolicy::wallet($merchantId,(int)$seed->wallet_id);
            $row=DB::table('merchant_ledger_checkpoints')->where('id',$id)->where('merchant_id',$merchantId)->lockForUpdate()->first();
            if (!$wallet || !$row || !MerchantLedgerPolicy::matches($wallet,$row) || $row->kind!=='opening') throw new RuntimeException('Opening identity changed.');
            $existing=DB::table('merchant_ledger_openings')->where('wallet_id',$wallet->id)->lockForUpdate()->first();
            if ($existing) {
                if ($existing->checkpoint_id===$id && $row->state==='approved') return 'done';
                throw new RuntimeException('Opening already exists.');
            }
            if ($row->state!=='candidate' || !$row->observed_at || Carbon::parse($row->observed_at)->lt(now()->subMinutes(10))
                || !MerchantLedgerPolicy::noPending($wallet)) throw new RuntimeException('Opening candidate stale or wallet busy.');
            $newer=DB::table('merchant_ledger_checkpoints')->where('wallet_id',$wallet->id)->where('id','<>',$row->id)
                ->whereNotNull('block_number')->where('block_number','>',$row->block_number)->exists();
            if ($newer) throw new RuntimeException('Newer checkpoint exists.');
            $proof=MerchantFinalizedBalanceProvider::validate(['network'=>$row->network,'address'=>$row->address,
                'block_number'=>(int)$row->block_number,'block_hash'=>$row->block_hash,'method'=>$row->method,
                'balances'=>MerchantLedgerPolicy::unitsJson($row->observed_units,$row->network)],$row->network,$row->address);
            DB::table('merchant_ledger_openings')->insert(['wallet_id'=>$wallet->id,'merchant_id'=>$merchantId,'checkpoint_id'=>$id,
                'network'=>$row->network,'address'=>$row->address,'wallet_role'=>$row->wallet_role,'block_number'=>$proof['block_number'],
                'block_hash'=>$proof['block_hash'],'method'=>$proof['method'],'opening_units'=>json_encode($proof['balances'],JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()]);
            return $this->finish($row,'approved',['approved_at'=>now()]);
        },3);
    }

    /** Compare known entries only. Equality does not prove complete scanner coverage. */
    private function compare(object $opening,array $proof): array
    {
        $credits=MerchantLedgerPolicy::unitsJson($opening->opening_units,$opening->network);
        $debits=array_fill_keys(array_keys($credits),'0');
        foreach (DB::table('merchant_ledger_entries')->where('wallet_id',$opening->wallet_id)->where('block_number','<=',$proof['block_number'])->orderBy('id')->cursor() as $entry) {
            if ((int)$entry->merchant_id!==(int)$opening->merchant_id || $entry->network!==$opening->network
                || (int)$entry->block_number<=(int)$opening->block_number || !isset($credits[$entry->asset])
                || ((int)$entry->block_number===$proof['block_number'] && $entry->block_hash!==$proof['block_hash'])
                || !in_array($entry->direction,['credit','debit'],true)) throw new RuntimeException('Ledger entry integrity failure.');
            if ($entry->direction==='credit') $credits[$entry->asset]=ExactUnits::add($credits[$entry->asset],$entry->amount_units);
            else $debits[$entry->asset]=ExactUnits::add($debits[$entry->asset],$entry->amount_units);
        }
        $out=[];
        foreach ($proof['balances'] as $asset=>$observed) {
            $negative=!OutgoingPreflight::sufficient($credits[$asset],$debits[$asset]);
            $value=ExactUnits::deficit($credits[$asset],$debits[$asset]);
            $expected=$negative?null:$value;
            $diff=$negative?ExactUnits::add($observed,ExactUnits::deficit($debits[$asset],$credits[$asset])):
                (OutgoingPreflight::sufficient($observed,$value)?ExactUnits::deficit($observed,$value):ExactUnits::deficit($value,$observed));
            $out[$asset]=['observed_units'=>$observed,'expected_units'=>$expected,'ledger_negative'=>$negative,
                'difference_units'=>$diff,'direction'=>$diff==='0'?'equal':($negative||OutgoingPreflight::sufficient($observed,$value)?'observed_higher':'observed_lower')];
        }
        return $out;
    }
}
