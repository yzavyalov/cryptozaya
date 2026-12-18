<?php
namespace App\Http\Controllers;
use Illuminate\Support\Facades\DB;
use App\Services\Operations\WalletBalanceSnapshot;
class BalanceController extends Controller {
 public function allUsersBalance(){abort_unless(auth()->user()->hasRole('admin'),403);return $this->show('wallets',null,'Users’ wallet balances');}
 public function allMerchantsBalance(){abort_unless(auth()->user()->hasRole('admin'),403);return $this->show('merchant_wallets',null,'Merchant wallet balances');}
 public function myBalance(){return $this->show('wallets',auth()->id(),'My balances');}
 private function show(string $table,?int $user,string $title){
  $owner=$table==='wallets'?'user_id':'merchant_id';$q=DB::table($table)->select('id','number','network',$owner.' as owner_id');if($user!==null)$q->where($owner,$user);
  $rows=$q->orderBy('id')->paginate(5);$balances=[];foreach($rows as $row)$balances[$row->id]=app(WalletBalanceSnapshot::class)->read($row->network,$row->number);
  return view('cabinet.operations.exact-balances',compact('rows','balances','title'));
 }
}
