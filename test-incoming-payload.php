<?php
require __DIR__.'/app/Services/Operations/TransferEvidence.php';
require __DIR__.'/app/Services/Operations/IncomingTransferPayload.php';
use App\Services\Operations\IncomingTransferPayload as P;
$a='0x'.str_repeat('a',40); $b='0x'.str_repeat('b',40); $t='0x'.str_repeat('c',40);
$d=['txid'=>'0x'.str_repeat('1',64),'block_hash'=>'0x'.str_repeat('2',64),'block'=>123,'type'=>'USDT','event_index'=>0,'token_address'=>$t,'from'=>$a,'to'=>$b,'amount'=>'1.000001'];
$f=fn($v)=>P::normalize('ethereum',$v,['USDT'=>$t]);
$r=$f($d);
if ($r['amount_units']!=='1000001'||$r['event_key']!=='log:0'||$r!==$f($d)) throw new RuntimeException('normalization');
if ($f(array_replace($d,['event_index'=>1]))['event_key']===$r['event_key']) throw new RuntimeException('index');
foreach ([['amount',1.0],['event_index',null],['block_hash','bad'],['token_address',$a],['amount','0.0000001']] as [$k,$v]) { try {$f(array_replace($d,[$k=>$v]));} catch (InvalidArgumentException) {continue;} throw new RuntimeException('accepted '.$k); }
if ($f(array_replace($d,['amount'=>'2']))['payload_hash']===$r['payload_hash']) throw new RuntimeException('conflict');
echo "PASS: normalization, event identity, invalid input, conflicting payload\n";
