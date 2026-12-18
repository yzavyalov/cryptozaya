<?php
require __DIR__.'/app/Services/Operations/OutgoingPreflight.php';
require __DIR__.'/app/Services/Operations/WalletBalanceSnapshot.php';
use App\Services\Operations\OutgoingPreflight as P;
function check($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
$q=P::describe('ethereum','ETH','1','2','2','1');
check($q['amount']==='0.000000000000000001' && $q['native_required']==='0.000000000000000002' && $q['sufficient'],'one wei exact');
$q=P::describe('tron','USDT','1234567','1234567','100000000','100000001');
check($q['amount']==='1.234567' && $q['fee']==='100.000001' && !$q['sufficient'],'token fee shortage');
$q=P::describe('tron','TRX','1000000','2100000','2100000','1100000');
check($q['native_required']==='2.1' && $q['sufficient'],'native exact boundary');
try {P::describe('tron','USDC','1','1','1','1');throw new LogicException('Unsupported asset accepted');} catch(RuntimeException){echo "PASS: unsupported asset\n";}
try {P::describe('ethereum','ETH','1','1','1','0');throw new LogicException('Zero fee accepted');} catch(RuntimeException){echo "PASS: zero fee rejected\n";}
