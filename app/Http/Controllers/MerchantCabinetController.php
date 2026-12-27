<?php

namespace App\Http\Controllers;

use App\Services\Merchants\MerchantIntegrationSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class MerchantCabinetController extends Controller
{
    private function own(int $id): object
    {
        abort_unless(auth()->check(),403);
        return DB::table('merchants as m')->join('merchant_user as u','u.merchant_id','=','m.id')
            ->where('u.user_id',auth()->id())->where('m.id',$id)->first(['m.id','m.name','m.status','m.cburl',
                DB::raw('CASE WHEN m.token IS NULL OR m.token = \'\' THEN 0 ELSE 1 END AS has_token')]) ?? abort(404);
    }

    private function password(Request $request): void
    {
        $password=$request->input('password');
        abort_unless(is_string($password) && strlen($password)<=1024 && Hash::check($password,(string)$request->user()->getAuthPassword()),403,'Current password required.');
    }

    private function headers(): array
    {
        return ['Cache-Control'=>'private, no-store, max-age=0','Pragma'=>'no-cache','Referrer-Policy'=>'no-referrer',
            'X-Content-Type-Options'=>'nosniff','X-Frame-Options'=>'DENY'];
    }

    public function index(int $merchant)
    {
        $owner=$this->own($merchant);
        $settings=DB::table('merchant_integration_settings')->where('merchant_id',$merchant)->first([
            'integration_mode','payment_wallets','requested_callback_url','token_issued_at','token_revision',
            DB::raw('CASE WHEN encrypted_token IS NULL THEN 0 ELSE 1 END AS retrievable_token')]);
        $selected=json_decode($settings->payment_wallets??'[]',true);
        $wallets=MerchantIntegrationSettings::WALLETS;
        $approved=config('merchant_callbacks.destinations.'.$merchant.'.url');
        $activeCallback=is_string($approved)?$approved:null;
        return response()->view('cabinet.merchants.integration',compact('owner','settings','selected','wallets','activeCallback'),200,$this->headers());
    }

    public function token(Request $request,int $merchant,string $action,MerchantIntegrationSettings $service)
    {
        $owner=$this->own($merchant);
        abort_unless(in_array((int)$owner->status,[1,2],true),403);
        $this->password($request);
        $revision=$request->input('expected_revision');
        if ($action==='issue') abort_unless(is_string($revision) && strlen($revision)<=36,422);
        $token=match($action) {
            'issue'=>$service->issue((int)auth()->id(),$merchant,$request->input('confirm_replace')==='1',$revision),
            'reveal','download'=>$service->reveal((int)auth()->id(),$merchant),
            default=>abort(404),
        };
        $headers=$this->headers();
        if ($action==='download') return response($token."\n",200,$headers+[
            'Content-Type'=>'text/plain; charset=UTF-8','Content-Disposition'=>'attachment; filename="merchant-'.$merchant.'-api-token.txt"',
            'Content-Security-Policy'=>"default-src 'none'; frame-ancestors 'none'; sandbox"]);
        // No cabinet layout, third-party libraries, Livewire snapshot or session flash contains the token.
        $nonce=Str::random(32);
        return response()->view('cabinet.merchants.token',compact('owner','token','nonce'),200,$headers+[
            'Content-Security-Policy'=>"default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-{$nonce}'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'"]);
    }

    public function save(Request $request,int $merchant,MerchantIntegrationSettings $service)
    {
        $owner=$this->own($merchant);
        abort_unless(in_array((int)$owner->status,[1,2],true),403);
        $this->password($request);
        $validation=Validator::make($request->only(['integration_mode','payment_wallets','requested_callback_url']),[
            'integration_mode'=>'required|in:h2h,redirect','payment_wallets'=>'sometimes|array|max:9',
            'payment_wallets.*'=>'required|string|distinct|in:'.implode(',',array_keys(MerchantIntegrationSettings::WALLETS)),
            'requested_callback_url'=>'nullable|string|max:512',
        ]);
        // No withInput(): submitted passwords must never be flashed.
        if ($validation->fails()) return back()->withErrors($validation);
        $data=$validation->validated();
        $service->configure((int)auth()->id(),$merchant,$data['integration_mode'],$data['payment_wallets']??[],$data['requested_callback_url']??null);
        return redirect()->route('merchant.integration',$merchant)->with('merchant_notice','Integration preferences saved. Live callback destination has not changed.');
    }
}
