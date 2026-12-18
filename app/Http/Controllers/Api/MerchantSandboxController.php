<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Services\Operations\SandboxPayload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MerchantSandboxController extends Controller
{
    public function deposit(Request $request) { return $this->create($request,'deposit'); }
    public function withdraw(Request $request) { return $this->create($request,'withdraw'); }
    private function create(Request $request,string $type) {
        if (!$request->isJson()) return response()->json(['code'=>'JSON_REQUIRED'],415);
        try { $data=SandboxPayload::normalize($type,$request->json()->all()); }
        catch (\InvalidArgumentException $e) { return response()->json(['code'=>$e->getMessage()],422); }
        $merchant=$request->attributes->get('merchant');
        $key=hash('sha256',$data['transaction_id']);
        $hash=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
        $result=DB::transaction(function() use ($merchant,$data,$key,$hash) {
            abort_unless(in_array((int)Merchant::whereKey($merchant->id)->lockForUpdate()->firstOrFail()->status,[1,2],true),403);
            $query=DB::table('merchant_sandbox_transactions')->where('merchant_id',$merchant->id);
            $existing=(clone $query)->where('request_key',$key)->first();
            if ($existing) return [hash_equals($existing->request_hash,$hash)?200:409,$existing];
            $id=(string)Str::uuid();
            DB::table('merchant_sandbox_transactions')->insert($data+['id'=>$id,'merchant_id'=>$merchant->id,'request_key'=>$key,'request_hash'=>$hash,'status'=>'created','created_at'=>now(),'updated_at'=>now()]);
            return [201,(clone $query)->where('id',$id)->first()];
        });
        return $result[0]===409?response()->json(['code'=>'IDEMPOTENCY_CONFLICT'],409):$this->result($result[1],$result[0]);
    }
    public function show(Request $request,string $id) {
        $row=DB::table('merchant_sandbox_transactions')->where('merchant_id',$request->attributes->get('merchant')->id)->where('id',$id)->first();
        return $row?$this->result($row,200):response()->json(['code'=>'NOT_FOUND'],404);
    }
    public function confirm(Request $request,string $id) { return $this->transition($request,$id,'successful'); }
    public function cancel(Request $request,string $id) { return $this->transition($request,$id,'cancelled'); }
    private function transition(Request $request,string $id,string $target) {
        $merchant=$request->attributes->get('merchant');
        return DB::transaction(function() use ($merchant,$id,$target) {
            abort_unless(in_array((int)Merchant::whereKey($merchant->id)->lockForUpdate()->firstOrFail()->status,[1,2],true),403);
            $query=DB::table('merchant_sandbox_transactions')->where('merchant_id',$merchant->id)->where('id',$id);
            $row=(clone $query)->lockForUpdate()->first();
            if (!$row) return response()->json(['code'=>'NOT_FOUND'],404);
            $decision=\App\Services\Operations\SandboxTransition::decide($row->status,$target);
            if ($decision==='conflict') return response()->json(['code'=>'STATUS_CONFLICT'],409);
            if ($decision==='change') {
                $query->update(['status'=>$target,'updated_at'=>now()]);
                app(\App\Services\Operations\SandboxCallbackOutbox::class)->enqueue($row,$target);
                $row->status=$target;
            }
            return $this->result($row,200);
        });
    }
    private function result(object $row,int $status) {
        return response()->json(['sandbox'=>true,'operation_id'=>$row->id,'transaction_id'=>$row->transaction_id,'user_id'=>$row->user_id,'type'=>$row->type,'network'=>$row->network,'currency'=>$row->currency,'amount'=>(string)$row->amount,'status'=>$row->status,'address'=>$row->address,'payment_reference'=>$row->type==='deposit'?'sandbox:'.$row->id:null,'txHash'=>null],$status);
    }
}
