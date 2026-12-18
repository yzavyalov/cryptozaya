<?php
require __DIR__.'/app/Services/Operations/TransferEvidence.php';
require __DIR__.'/app/Services/Operations/SandboxPayload.php';
use App\Services\Operations\SandboxPayload as P;
$base=['currency'=>'USDT (trc20)','amount'=>'1.25','transaction_id'=>'test-1','user_id'=>1];
function check($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
check(P::normalize('deposit',$base)['amount']==='1.250000','exact amount');
check(P::normalize('deposit',$base)['address']===null,'no deposit address');
check(P::normalize('deposit',$base)===P::normalize('deposit',array_replace($base,['amount'=>'01.250000','user_id'=>'01'])),'canonical retry');
foreach(['amount'=>[1.25,'0','1.0000001','1e2'],'currency'=>['USDC (trc20)','USD'],'transaction_id'=>['','a b'],'currency_to'=>['ETH']] as $field=>$values)foreach($values as $v){$rejected=false;try{P::normalize('deposit',array_replace($base,[$field=>$v]));}catch(InvalidArgumentException){$rejected=true;}check($rejected,'reject '.$field.' '.json_encode($v));}
check(P::normalize('withdraw',array_replace($base,['address'=>'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t']))['network']==='tron','TRON withdrawal');
$rejected=false;try{P::normalize('withdraw',$base+['address'=>'invalid']);}catch(InvalidArgumentException){$rejected=true;}check($rejected,'invalid address');
