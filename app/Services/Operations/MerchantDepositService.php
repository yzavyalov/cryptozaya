<?php
namespace App\Services\Operations;
use App\Models\Merchant;
use App\Services\Merchants\Payments\MerchantPaymentLinks;
use App\Services\Merchants\Payments\MerchantCheckout;
use App\Services\Operations\Sweep\MerchantSweepWallets;
use App\Services\Operations\Fees\MerchantFeePolicy;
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
   $context=MerchantPaymentLinks::enabled()?MerchantPaymentLinks::context((int)$owner->id,$d):null;
   if (($context['mode']??null)==='redirect') {
    if (!MerchantCheckout::enabled()) return response()->json(['code'=>'REDIRECT_NOT_AVAILABLE'],409);
    $context=MerchantCheckout::prepare((int)$owner->id,$context);
   }
   $raw=($d['network']==='ethereum'?app(EthereumService::class):app(TronService::class))->createWallet();$w=$raw['data']??$raw;
   $address=RecipientAddress::canonical($d['network'],(string)($w['address']??''));
   if(!$address||empty($w['encrypted_private_key'])||empty($w['publicKey'])||empty($w['hex']))throw new \RuntimeException('Wallet unavailable');
   if ($context!==null) $this->validateGateway($d['network'],$address,$w);
   if ($address===MerchantFeePolicy::serviceAddress($d['network']) || ($d['network']==='tron' && TransferEvidence::tronAddress($address)==='41'.str_repeat('0',40))) throw new \RuntimeException('Invalid deposit address');
   foreach(['wallets','merchant_wallets'] as $table){if(MerchantSweepWallets::addressQuery($table,$d['network'],$address)->lockForUpdate()->first(['id']))throw new \RuntimeException('Address collision');}
   MerchantWallet::create(['merchant_id'=>$owner->id,'merchant_user_id'=>$d['user_id'],'merchant_transaction_id'=>$d['transaction_id'],'status'=>1,'network'=>$d['network'],'number'=>$address,'hex'=>$w['hex'],'public_key'=>$w['publicKey'],'private_key'=>EncodeService::encrypte(json_encode($w['encrypted_private_key'],JSON_THROW_ON_ERROR))]);
   $tx=Merchanttransaction::create(['merchant_id'=>$owner->id,'type_transactions'=>1,'status'=>1,'network'=>$d['network'],'wallet_to'=>$address,'merchant_system_user_id'=>$d['user_id'],'merchant_system_transaction_id'=>$d['transaction_id'],'sum'=>$d['amount'],'currency_id'=>$currency->id]);
   $expiry=(int)config('merchant_processing.deposit_expiry_minutes',0);
   if($expiry<0||$expiry>10080)throw new \RuntimeException('Invalid deposit expiration policy');
   $fields=['merchant_id'=>$owner->id,'request_key'=>$key,'request_hash'=>$hash,'merchant_transaction_id'=>$tx->id,'expires_at'=>$expiry>0?now()->addMinutes($expiry):null,'created_at'=>now(),'updated_at'=>now()];
   if ($context!==null) $fields['payment_context']=json_encode($context,JSON_THROW_ON_ERROR);
   if (($context['mode']??null)==='redirect') $fields+=MerchantCheckout::issue((int)$owner->id,(int)$tx->id);
   DB::table('merchant_deposit_requests')->insert($fields);
   return $this->result($tx,$d,201);
  });}catch(\Throwable $e){return response()->json(['code'=>'DEPOSIT_UNAVAILABLE'],503);}
 }
 /** A malformed encrypted key or inconsistent hex address must not become a payable H2H order. */
 private function validateGateway(string $network,string $address,array $wallet): void {
  $hex=$network==='ethereum'?$address:TransferEvidence::tronAddress($address);
  $envelope=$wallet['encrypted_private_key']??null;
  if (!is_string($wallet['hex']??null) || strtolower($wallet['hex'])!==$hex
      || !is_string($wallet['publicKey']??null) || !preg_match('/^(?:0x)?04[0-9a-f]{128}$/iD',$wallet['publicKey'])
      || !is_array($envelope)
      || !preg_match('/^[0-9a-f]{24}$/iD',is_string($envelope['iv']??null)?$envelope['iv']:'')
      || !preg_match('/^[0-9a-f]{32}$/iD',is_string($envelope['tag']??null)?$envelope['tag']:'')
      || !preg_match('/^(?:[0-9a-f]{128}|[0-9a-f]{132})$/iD',is_string($envelope['content']??null)?$envelope['content']:''))
      throw new \RuntimeException('Wallet response invalid');
 }
 private function result(Merchanttransaction $tx,array $d,int $status){
  $request=DB::table('merchant_deposit_requests')->where('merchant_transaction_id',$tx->id)->where('merchant_id',$tx->merchant_id)->first();
  $asset=CurrencyService::curencyForTronBlockchain($d['currency']);
  $progress=MerchantDepositProgress::response(MerchantDepositProgress::units($tx,$asset,$request->expires_at));
  if (!in_array((int)$tx->status,[1,2],true) || ((int)$tx->status===2)!==in_array($progress['payment_status'],['paid','overpaid'],true)) $progress['payment_status']='review_required';
  $payment=MerchantCheckout::api($tx,$request,$d['currency'],$progress);
  return response()->json(['operation_id'=>$tx->id,'transaction_id'=>$d['transaction_id'],'user_id'=>$d['user_id'],'network'=>$d['network'],'currency'=>$d['currency'],'amount'=>$d['amount'],'address'=>$tx->wallet_to,'status'=>(int)$tx->status]+$progress+$payment,$status)->header('Cache-Control','private, no-store');}
}
