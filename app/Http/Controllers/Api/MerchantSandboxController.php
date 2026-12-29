<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Services\Merchants\MerchantApiAccess;
use App\Services\Merchants\Payments\MerchantSandboxCheckout;
use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\SandboxPayload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MerchantSandboxController extends Controller
{
    private function lockedOwner(Request $request): Merchant
    {
        $identity=$request->attributes->get('merchant');
        $actor=$request->attributes->get('sandbox_cabinet_user_id');
        $owner=is_int($actor) && $identity instanceof Merchant?
            MerchantApiAccess::lockedCabinet((int)$identity->id,$actor):MerchantApiAccess::locked($identity,true);
        abort_unless($owner,403,'Merchant unavailable.');
        return $owner;
    }

    public function deposit(Request $request) { return $this->create($request,'deposit'); }
    public function withdraw(Request $request) { return $this->create($request,'withdraw'); }
    private function create(Request $request,string $type) {
        if (!$request->isJson()) return response()->json(['code'=>'JSON_REQUIRED'],415);
        try { $data=SandboxPayload::normalize($type,$request->json()->all()); }
        catch (\InvalidArgumentException $e) { return response()->json(['code'=>$e->getMessage()],422); }
        $mode=$request->json('integration_mode','h2h');
        if (!in_array($mode,['h2h','redirect'],true) || ($mode==='redirect' && $type!=='deposit'))
            return response()->json(['code'=>'INVALID_INTEGRATION_MODE'],422);
        // Keep the historical H2H fingerprint exactly as it was.
        if ($mode==='redirect') $data['integration_mode']='redirect';
        $key=hash('sha256',$data['transaction_id']);
        $hash=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
        $result=DB::transaction(function() use ($request,$data,$key,$hash) {
            $merchant=$this->lockedOwner($request);
            $query=DB::table('merchant_sandbox_transactions')->where('merchant_id',$merchant->id);
            $existing=(clone $query)->where('request_key',$key)->first();
            if ($existing) return [hash_equals($existing->request_hash,$hash)?200:409,$existing];
            if (($data['integration_mode']??null)==='redirect' && !MerchantSandboxCheckout::enabled()) return [503,null];
            if (($data['integration_mode']??null)==='redirect') {
                $data['requested_units']=MerchantSandboxCheckout::parse((object)$data,$data['amount']);
                $data['received_units']='0';
            }
            $id=(string)Str::uuid();
            DB::table('merchant_sandbox_transactions')->insert($data+['id'=>$id,'merchant_id'=>$merchant->id,'request_key'=>$key,'request_hash'=>$hash,'status'=>'created','created_at'=>now(),'updated_at'=>now()]);
            return [201,(clone $query)->where('id',$id)->first()];
        });
        if ($result[0]===503) return response()->json(['code'=>'SANDBOX_CHECKOUT_DISABLED'],503);
        return $result[0]===409?response()->json(['code'=>'IDEMPOTENCY_CONFLICT'],409):$this->result($result[1],$result[0]);
    }
    public function show(Request $request,string $id) {
        return DB::transaction(function() use ($request,$id) {
            $owner=$this->lockedOwner($request);
            $row=DB::table('merchant_sandbox_transactions')->where('merchant_id',$owner->id)->where('id',$id)->first();
            return $row?$this->result($row,200):response()->json(['code'=>'NOT_FOUND'],404);
        },3);
    }
    public function confirm(Request $request,string $id) { return $this->transition($request,$id,'successful'); }
    public function cancel(Request $request,string $id) { return $this->transition($request,$id,'cancelled'); }
    public function simulate(Request $request,string $id) {
        if (!$request->isJson()) return response()->json(['code'=>'JSON_REQUIRED'],415);
        return $this->transition($request,$id,'simulate');
    }
    private function transition(Request $request,string $id,string $target) {
        return DB::transaction(function() use ($id,$target,$request) {
            $merchant=$this->lockedOwner($request);
            $query=DB::table('merchant_sandbox_transactions')->where('merchant_id',$merchant->id)->where('id',$id);
            $row=(clone $query)->lockForUpdate()->first();
            if (!$row) return response()->json(['code'=>'NOT_FOUND'],404);
            if (MerchantSandboxCheckout::isRedirect($row)) {
                if (!MerchantSandboxCheckout::enabled()) return response()->json(['code'=>'SANDBOX_CHECKOUT_DISABLED'],503);
                if ($target==='simulate' || $target==='successful') {
                    if ($target==='successful' && $row->status==='successful') return $this->result($row,200);
                    $units=$target==='successful'?MerchantSandboxCheckout::expected($row):
                        MerchantSandboxCheckout::parse($row,$request->json('received_amount'));
                    if ($units===null) return response()->json(['code'=>'INVALID_AMOUNT'],422);
                    $current=OutgoingPreflight::integer($row->received_units??'0');
                    if ($row->status==='cancelled') return response()->json(['code'=>'STATUS_CONFLICT'],409);
                    if ($units===$current) return $this->result($row,200);
                    if ($row->status!=='created' || !OutgoingPreflight::sufficient($units,$current))
                        return response()->json(['code'=>'STATUS_CONFLICT'],409);
                    $state=OutgoingPreflight::sufficient($units,MerchantSandboxCheckout::expected($row))?'successful':'created';
                    $query->update(['received_units'=>$units,'status'=>$state,'updated_at'=>now()]);
                    $row->received_units=$units;
                    $row->status=$state;
                    if ($state==='successful') app(\App\Services\Operations\SandboxCallbackOutbox::class)->enqueue($row,$state);
                    return $this->result($row,200);
                }
            } elseif ($target==='simulate') return response()->json(['code'=>'INVALID_INTEGRATION_MODE'],422);
            $decision=\App\Services\Operations\SandboxTransition::decide($row->status,$target);
            if ($decision==='conflict') return response()->json(['code'=>'STATUS_CONFLICT'],409);
            if ($decision==='change') {
                $query->update(['status'=>$target,'updated_at'=>now()]);
                $row->status=$target;
                app(\App\Services\Operations\SandboxCallbackOutbox::class)->enqueue($row,$target);
            }
            return $this->result($row,200);
        });
    }
    private function result(object $row,int $status) {
        $body=['sandbox'=>true,'operation_id'=>$row->id,'transaction_id'=>$row->transaction_id,'user_id'=>$row->user_id,'type'=>$row->type,'network'=>$row->network,'currency'=>$row->currency,'amount'=>(string)$row->amount,'status'=>$row->status,'address'=>$row->address,'payment_reference'=>$row->type==='deposit'?'sandbox:'.$row->id:null,'txHash'=>null];
        if (MerchantSandboxCheckout::isRedirect($row)) {
            $progress=MerchantSandboxCheckout::progress($row);
            $body['amount']=$progress['requested_amount'];
            $body+=['integration_mode'=>'redirect','checkout_url'=>MerchantSandboxCheckout::url($row)]+$progress;
        }
        return response()->json($body,$status)->header('Cache-Control','private, no-store');
    }
}
