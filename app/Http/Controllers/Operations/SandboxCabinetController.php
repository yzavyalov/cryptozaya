<?php
namespace App\Http\Controllers\Operations;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\MerchantSandboxController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use App\Services\Operations\SandboxCallbackSettings;
use App\Services\Merchants\MerchantApiAccess;
final class SandboxCabinetController extends Controller {
    private function merchant($id) { return auth()->user()->merchants()->where('merchants.id',$id)->whereIn('merchants.status',[1,2])->firstOrFail(); }
    public function index() {
        $merchants=auth()->user()->merchants()->whereIn('merchants.status',[1,2])->get(['merchants.id','merchants.name']);
        $ids=$merchants->pluck('id');
        $rows=DB::table('merchant_sandbox_transactions')->whereIn('merchant_id',$ids)->orderByDesc('created_at')->paginate(20,['*'],'operations');
        $callbacks=DB::table('merchant_sandbox_callback_outbox')->whereIn('merchant_id',$ids)->orderByDesc('created_at')->paginate(20,['id','event','status','attempts','http_status','created_at'],'callbacks');
        $settings=DB::table('sandbox_callback_settings')->whereIn('merchant_id',$ids)->get(['merchant_id','url'])->keyBy('merchant_id');
        return response()->view('cabinet.operations.sandbox',compact('merchants','rows','callbacks','settings'))->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }
    public function saveCallback(Request $request)
    {
        $id=$request->input('merchant_id');
        $url=$request->input('url');
        $secret=$request->input('secret');
        // Do not flash submitted secrets to session or validation old input.
        if (!(is_int($id)||is_string($id)) || !preg_match('/^[1-9][0-9]{0,18}$/D',(string)$id)
            || !is_string($url) || !SandboxCallbackSettings::validUrl($url)
            || !is_string($secret) || !SandboxCallbackSettings::validSecret($secret)) {
            return back()->with('sandbox_result','Invalid HTTPS URL or secret (64 hexadecimal characters required).');
        }
        $merchant=$this->merchant($id);
        DB::transaction(function () use ($merchant,$url,$secret) {
            // Re-check membership and active state while saving; no outgoing HTTP request.
            $owner=MerchantApiAccess::lockedCabinet((int)$merchant->id,(int)auth()->id());
            abort_unless($owner,403);
            DB::table('sandbox_callback_settings')->upsert([[
                'merchant_id'=>$owner->id,'url'=>$url,'encrypted_secret'=>Crypt::encryptString($secret),
                'created_at'=>now(),'updated_at'=>now(),
            ]],['merchant_id'],['url','encrypted_secret','updated_at']);
        });
        return back()->with('sandbox_result','Test callback saved. Delivery requires operator approval and global enablement.');
    }

    public function create(Request $request) {
        $data=$request->validate(['merchant_id'=>'required|integer','type'=>'required|in:deposit,withdraw','integration_mode'=>'sometimes|required|in:h2h,redirect','currency'=>'required|string','amount'=>'required|string','user_id'=>'required|string','transaction_id'=>'required|string','address'=>'nullable|string']);
        $merchant=$this->merchant($data['merchant_id']);
        $internal=Request::create('/','POST',[],[],[],['CONTENT_TYPE'=>'application/json'],json_encode($data,JSON_THROW_ON_ERROR));
        $internal->attributes->set('merchant',$merchant);
        $internal->attributes->set('sandbox_cabinet_user_id',(int)auth()->id());
        $api=app(MerchantSandboxController::class);
        $response=$data['type']==='deposit'?$api->deposit($internal):$api->withdraw($internal);
        return back()->with('sandbox_result',$response->getStatusCode().' '.($response->getData(true)['code']??'OK'));
    }
    public function transition(Request $request,string $id,string $action) {
        $row=DB::table('merchant_sandbox_transactions')->where('id',$id)->first(); abort_unless($row,404);
        $request->attributes->set('merchant',$this->merchant($row->merchant_id));
        $request->attributes->set('sandbox_cabinet_user_id',(int)auth()->id());
        $api=app(MerchantSandboxController::class);
        if ($action==='simulate') {
            $data=$request->validate(['received_amount'=>'required|string|max:17']);
            $internal=Request::create('/','POST',[],[],[],['CONTENT_TYPE'=>'application/json'],json_encode($data,JSON_THROW_ON_ERROR));
            $internal->attributes->set('merchant',$request->attributes->get('merchant'));
            $internal->attributes->set('sandbox_cabinet_user_id',(int)auth()->id());
            $response=$api->simulate($internal,$id);
        } else $response=$action==='confirm'?$api->confirm($request,$id):$api->cancel($request,$id);
        return back()->with('sandbox_result',$response->getStatusCode().' '.($response->getData(true)['code']??'OK'));
    }
}
