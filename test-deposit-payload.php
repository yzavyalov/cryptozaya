<?php
foreach(['TransferEvidence','OutgoingPreflight','WalletBalanceSnapshot','DepositPayload'] as $c)require __DIR__.'/app/Services/Operations/'.$c.'.php';
use App\Services\Operations\DepositPayload;
$base=['currency'=>'ETH','amount'=>'0.000000000000000001','user_id'=>1,'transaction_id'=>'test-1'];
foreach([[[],true],[['amount'=>'0'],false],[['amount'=>1.2],false],[['amount'=>'1e2'],false],[['currency'=>'USDC (trc20)'],false],[['transaction_id'=>''],false],[['currency_to'=>'TRX'],false],[['amount'=>'1.0000000000000000001'],false],[['amount'=>'1.000'],true]] as [$change,$ok]){try{$r=DepositPayload::normalize(array_replace($base,$change));$valid=true;}catch(InvalidArgumentException){$valid=false;}if($valid!==$ok)throw new RuntimeException('Unexpected result');echo "PASS: ".json_encode($change).PHP_EOL;}
