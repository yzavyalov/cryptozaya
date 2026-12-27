<?php
namespace App\Services\Operations;
use App\Models\Merchant;
use App\Models\MerchantWallet;
use App\Models\Merchanttransaction;
use App\Services\EncodeService;
use App\Services\Ethereum\EthereumService;
use App\Services\Tron\TronService;
use Illuminate\Support\Facades\DB;
final class MerchantDepositService {
 public function create(Merchant $merchant,array $input) {
  try {$d=DepositPayload::normalize($input);} catch(\InvalidArgumentException $e){return response()->json(['code'=>$e->getMessage()],422);}
  $key=hash('sha256',$d['transaction_id']);$hash=hash('sha256',json_encode($d,JSON_THROW_ON_ERROR));
  try {return DB::transaction(function() use($merchant,$d,$key,$hash){
   $owner=Merchant::whereKey($merchant->id)->lockForUpdate()->firstOrFail();
   if((int)$owner->status!==2||!hash_equals((string)$owner->token,(string)$merchant->token)) return response()->json(['code'=>'MERCHANT_INACTIVE'],403);
   $old=DB::table('merchant_deposit_requests')->where('merchant_id',$owner->id)->where('request_key',$key)->first();
   if($old){if(!hash_equals($old->request_hash,$hash))return response()->json(['code'=>'IDEMPOTENCY_CONFLICT'],409);return $this->result(Merchanttransaction::whereKey($old->merchant_transaction_id)->where('merchant_id',$owner->id)->firstOrFail(),$d,200);}
   if(Merchanttransaction::where('merchant_id',$owner->id)->where('type_transactions',1)->where('merchant_system_transaction_id',$d['transaction_id'])->exists())return response()->json(['code'=>'LEGACY_OPERATION_EXISTS'],409);
   $currency=DB::table('currencies')->where('name',$d['currency'])->where('network',$d['network'])->first();if(!$currency)return response()->json(['code'=>'INVALID_CURRENCY'],422);
   $raw=($d['network']==='ethereum'?app(EthereumService::class):app(TronService::class))->createWallet();$w=$raw['data']??$raw;
   $address=RecipientAddress::canonical($d['network'],(string)($w['address']??''));
   if(!$address||empty($w['encrypted_private_key'])||empty($w['publicKey'])||empty($w['hex']))throw new \RuntimeException('Wallet unavailable');
   foreach(['wallets','merchant_wallets'] as $table){if(DB::table($table)->where('network',$d['network'])->where('number',$address)->exists())throw new \RuntimeException('Address collision');}
   MerchantWallet::create(['merchant_id'=>$owner->id,'merchant_user_id'=>$d['user_id'],'merchant_transaction_id'=>$d['transaction_id'],'status'=>1,'network'=>$d['network'],'number'=>$address,'hex'=>$w['hex'],'public_key'=>$w['publicKey'],'private_key'=>EncodeService::encrypte(json_encode($w['encrypted_private_key'],JSON_THROW_ON_ERROR))]);
   $tx=Merchanttransaction::create(['merchant_id'=>$owner->id,'type_transactions'=>1,'status'=>1,'network'=>$d['network'],'wallet_to'=>$address,'merchant_system_user_id'=>$d['user_id'],'merchant_system_transaction_id'=>$d['transaction_id'],'sum'=>$d['amount'],'currency_id'=>$currency->id]);
   $expiry=(int)config('merchant_processing.deposit_expiry_minutes',0);
   if($expiry<0||$expiry>10080)throw new \RuntimeException('Invalid deposit expiration policy');
   DB::table('merchant_deposit_requests')->insert(['merchant_id'=>$owner->id,'request_key'=>$key,'request_hash'=>$hash,'merchant_transaction_id'=>$tx->id,'expires_at'=>$expiry>0?now()->addMinutes($expiry):null,'created_at'=>now(),'updated_at'=>now()]);
   return $this->result($tx,$d,201);
  });}catch(\Throwable $e){return response()->json(['code'=>'DEPOSIT_UNAVAILABLE'],503);}
 }
 private function result(Merchanttransaction $tx,array $d,int $status){
  $request=DB::table('merchant_deposit_requests')->where('merchant_transaction_id',$tx->id)->where('merchant_id',$tx->merchant_id)->first();
  $asset=CurrencyService::curencyForTronBlockchain($d['currency']);
  $progress=MerchantDepositProgress::response(MerchantDepositProgress::units($tx,$asset,$request->expires_at));
  return response()->json(['operation_id'=>$tx->id,'transaction_id'=>$d['transaction_id'],'user_id'=>$d['user_id'],'network'=>$d['network'],'currency'=>$d['currency'],'amount'=>$d['amount'],'address'=>$tx->wallet_to,'status'=>(int)$tx->status]+$progress,$status);}
}
