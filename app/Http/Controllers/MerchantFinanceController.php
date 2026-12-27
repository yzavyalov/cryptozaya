<?php

namespace App\Http\Controllers;

use App\Services\Merchants\MerchantFinanceAccess;
use App\Services\Merchants\MerchantFinanceHistory;
use App\Services\Merchants\MerchantWalletProvisioning;
use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\Balances\MerchantBalanceRefresh;
use App\Services\Operations\Balances\MerchantBalanceReport;
use App\Services\Operations\Funding\MerchantFundingPolicy;
use App\Services\Operations\Funding\MerchantFundingRequests;
use App\Services\Operations\Fees\MerchantFeePolicy;
use App\Services\Operations\Ledger\MerchantLedgerPolicy;
use App\Services\Operations\Sweep\MerchantSweepWallets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class MerchantFinanceController extends Controller
{
    private function owner(int $merchant): object
    {
        abort_unless(auth()->check(),403);
        return MerchantFinanceAccess::member((int)auth()->id(),$merchant);
    }

    private function password(Request $request): void
    {
        $password=$request->input('password');
        abort_unless(is_string($password) && strlen($password)<=1024 && Hash::check($password,(string)$request->user()->getAuthPassword()),403,'Current password required.');
    }

    private function headers(): array
    {
        return ['Cache-Control'=>'private, no-store, max-age=0','Referrer-Policy'=>'no-referrer','X-Frame-Options'=>'DENY'];
    }

    public function index(Request $request,int $merchant,MerchantBalanceReport $report,MerchantFinanceHistory $history)
    {
        $owner=$this->owner($merchant);
        $tab=$request->query('tab','balances');
        abort_unless(in_array($tab,['balances','funding','deposits','payouts','fees','ledger'],true),404);
        $data=['owner'=>$owner,'tab'=>$tab,'active'=>(int)$owner->status===2,
            'refreshEnabled'=>MerchantBalancePolicy::refreshEnabled(),'fundingEnabled'=>MerchantFundingPolicy::enabled(),
            'executionEnabled'=>MerchantFundingPolicy::executionEnabled(),'broadcastEnabled'=>config('merchant_processing.funding_broadcast')===true];
        if ($tab==='balances') {
            $data['balances']=$report->report($merchant);
            $data['wallets']=DB::table('merchant_wallets')->where('merchant_id',$merchant)->whereIn('status',[2,3])
                ->whereIn('network',['tron','ethereum'])->orderBy('network')->orderBy('status')->get(['id','merchant_id','number','network','status']);
            foreach ($data['wallets'] as $wallet) {
                $wallet->address=MerchantSweepWallets::uniqueAddress($wallet,false);
                $wallet->valid=$wallet->address!==null && $wallet->address!==MerchantFeePolicy::serviceAddress($wallet->network) &&
                    $data['wallets']->where('network',$wallet->network)->where('status',$wallet->status)->count()===1;
                $opening=$wallet->valid?DB::table('merchant_ledger_openings')->where('wallet_id',$wallet->id)->first():null;
                $wallet->opening=$opening!==null && MerchantLedgerPolicy::matches($wallet,$opening);
            }
            $data['depositWallets']=DB::table('merchant_wallets')->where('merchant_id',$merchant)->where('status',1)
                ->whereIn('network',['tron','ethereum'])->orderByDesc('id')->paginate(20,['id','number','network','status'])->withQueryString();
        } elseif ($tab==='funding') {
            $data['policies']=DB::table('merchant_funding_policies')->where('merchant_id',$merchant)->get([
                'network','asset','automatic','minimum_units','target_units','revision'])->keyBy(fn($r)=>$r->network.':'.$r->asset);
            $data['requestKey']=(string)Str::uuid();
            $data['rows']=$history->funding($merchant);
        } else {
            $data['rows']=match($tab) {
                'deposits','payouts'=>$history->transactions($merchant,$tab),
                'fees'=>$history->fees($merchant),'ledger'=>$history->ledger($merchant),
            };
        }
        return response()->view('cabinet.merchants.finance',$data,200,$this->headers());
    }

    public function provision(Request $request,int $merchant,MerchantWalletProvisioning $service)
    {
        $owner=$this->owner($merchant);
        abort_unless(in_array((int)$owner->status,[1,2],true),403);
        $this->password($request);
        $v=Validator::make($request->only(['network','role']),['network'=>'required|in:tron,ethereum','role'=>'required|in:2,3']);
        abort_if($v->fails(),422);
        try {
            $service->create((int)auth()->id(),$merchant,$v->validated()['network'],(int)$v->validated()['role']);
        } catch (\Throwable) {
            return $this->back($merchant,'balances','Wallet provisioning unavailable. No payment or transfer was requested.');
        }
        return $this->back($merchant,'balances','Wallet provisioned. Ledger opening still requires operator approval.');
    }

    public function refresh(Request $request,int $merchant,MerchantBalanceRefresh $refresh)
    {
        $owner=$this->owner($merchant);
        abort_unless((int)$owner->status===2 && MerchantBalancePolicy::refreshEnabled(),503,'Balance refresh unavailable.');
        $data=Validator::make($request->only(['wallet_id','asset']),['wallet_id'=>'required|integer|min:1','asset'=>'required|string|max:8']);
        abort_if($data->fails(),422);
        $v=$data->validated();
        $wallet=DB::table('merchant_wallets')->where('merchant_id',$merchant)->where('id',$v['wallet_id'])->first(['network']);
        abort_unless($wallet,404);
        abort_unless(isset(MerchantBalancePolicy::assets($wallet->network)[$v['asset']]),422);
        try { $refresh->request($merchant,(int)$v['wallet_id'],$v['asset'],(int)auth()->id()); }
        catch (RuntimeException|InvalidArgumentException $e) { return $this->back($merchant,'balances','Refresh request unavailable.'); }
        return $this->back($merchant,'balances','Balance refresh queued. Reload after processing.');
    }

    private function back(int $merchant,string $tab,string $message)
    {
        return redirect()->route('merchant.finance',['merchant'=>$merchant,'tab'=>$tab])->with('finance_notice',$message);
    }

    public function funding(Request $request,int $merchant,string $action,MerchantFundingRequests $service)
    {
        $owner=$this->owner($merchant);
        $this->password($request);
        if (in_array($action,['manual','configure'],true))
            abort_unless((int)$owner->status===2 && MerchantFundingPolicy::enabled(),503,'Funding planning unavailable.');
        $actor=(int)auth()->id();
        // Never accept a recipient address, wallet ID or fee quote from this form.
        if ($action==='cancel') {
            $id=$request->input('request_id');
            abort_unless(is_string($id) && Str::isUuid($id),422);
            abort_unless(DB::table('merchant_funding_requests')->where('merchant_id',$merchant)->where('id',$id)->exists(),404);
            try { $cancelled=$service->cancel($merchant,$id,$actor); }
            catch (RuntimeException) { abort(409,'Funding request unavailable.'); }
            abort_unless($cancelled,409,'Already claimed or no longer cancellable.');
            return $this->back($merchant,'funding','Funding request cancelled.');
        }
        $pair=$request->input('pair');
        abort_unless(is_string($pair) && strlen($pair)<=32 && substr_count($pair,':')===1,422);
        [$network,$asset]=explode(':',$pair);
        abort_unless(isset(MerchantBalancePolicy::assets($network)[$asset]),422);
        $rules=match($action) {
            'manual'=>['amount'=>'required|string|max:40','request_key'=>'required|uuid'],
            'configure'=>['minimum'=>'required|string|max:40','target'=>'required|string|max:40','revision'=>'required|integer|min:0','automatic'=>'required|in:0,1'],
            'disable'=>[],
            default=>abort(404),
        };
        $validation=Validator::make($request->only(array_keys($rules)),$rules);
        abort_if($validation->fails(),422);
        $v=$validation->validated();
        try {
            if ($action==='manual') {
                $r=$service->manual($merchant,$network,$asset,$v['amount'],$v['request_key'],$actor);
                return $this->back($merchant,'funding','Funding request recorded: '.$r->id.' ('.$r->state.').');
            }
            if ($action==='configure') {
                $service->configure($merchant,$network,$asset,$v['minimum'],$v['target'],(string)$v['automatic']==='1',$actor,(int)$v['revision']);
                return $this->back($merchant,'funding','Funding policy saved.');
            }
            $service->disable($merchant,$network,$asset,$actor);
            return $this->back($merchant,'funding','Automatic funding disabled. Unclaimed automatic requests cancelled.');
        } catch (RuntimeException|InvalidArgumentException $e) {
            return $this->back($merchant,'funding','Funding request rejected. Check wallets, amounts, policy revision and outstanding operations.');
        }
    }
}
