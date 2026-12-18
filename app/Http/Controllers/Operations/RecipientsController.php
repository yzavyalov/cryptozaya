<?php
namespace App\Http\Controllers\Operations;
use App\Http\Controllers\Controller;
use App\Models\Wallet;
use App\Services\Operations\RecipientAddress;
use App\Services\Ethereum\EthereumService;
use App\Services\Tron\TronService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RecipientsController extends Controller {
    private function transfers() {
        return DB::table('outgoing_transfer_attempts')->where('user_id',auth()->id())
            ->where('source','manual')->where('wallet_type','wallet')->where('status','confirmed');
    }
    private function recipient(string $id): object {
        $row=$this->transfers()->where('id',$id)->first();
        abort_unless($row && RecipientAddress::canonical($row->network,$row->recipient)!==null,404);
        return $row;
    }
    public function index(Request $request) {
        $labels=DB::table('recipient_labels')->where('user_id',auth()->id())->pluck('label','recipient_key');
        $items=[];
        foreach ($this->transfers()->orderByDesc('updated_at')->orderByDesc('id')->cursor() as $row) {
            $address=RecipientAddress::canonical($row->network,$row->recipient);
            if ($address===null) continue;
            $key=RecipientAddress::key($row->network,$address);
            if (!isset($items[$key])) $items[$key]=['id'=>$row->id,'address'=>$address,'network'=>$row->network,'label'=>$labels[$key]??'','last'=>$row,'assets'=>[]];
            $items[$key]['assets'][$row->asset]=true;
        }
        $search=trim((string)$request->query('q',''));
        $items=array_values(array_filter($items,fn($r)=>$search==='' || mb_stripos($r['label'].' '.$r['address'].' '.$r['network'],$search)!==false));
        $page=max(1,(int)$request->query('page',1));
        $recipients=new \Illuminate\Pagination\LengthAwarePaginator(array_slice($items,($page-1)*20,20),count($items),20,$page,['path'=>$request->url(),'query'=>$request->query()]);
        return view('cabinet.operations.recipients',compact('recipients','search'));
    }
    public function label(Request $request,string $id) {
        $row=$this->recipient($id);
        $data=$request->validate(['label'=>'nullable|string|max:100']);
        $key=RecipientAddress::key($row->network,$row->recipient);
        DB::table('recipient_labels')->upsert([['user_id'=>auth()->id(),'recipient_key'=>$key,'label'=>trim($data['label']??''),'created_at'=>now(),'updated_at'=>now()]],['user_id','recipient_key'],['label','updated_at']);
        return redirect()->route('recipients.index');
    }
    public function select(string $id) {
        $recipient=$this->recipient($id);
        $wallets=Wallet::where('user_id',auth()->id())->where('network',$recipient->network)
            ->where(fn($q)=>$q->whereNull('is_hidden')->orWhere('is_hidden',false))->orderBy('id')->paginate(5,['id','number','label','network']);
        $balances=[];
        foreach ($wallets as $wallet) {
            $balances[$wallet->id]=app(\App\Services\Operations\WalletBalanceSnapshot::class)->read($wallet->network,$wallet->number);
        }
        return view('cabinet.operations.recipient-select',compact('recipient','wallets','balances'));
    }
}
