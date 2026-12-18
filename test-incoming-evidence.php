<?php
require __DIR__.'/app/Services/Operations/TransferEvidence.php';
require __DIR__.'/app/Services/Operations/IncomingTransferEvidence.php';
use App\Services\Operations\IncomingTransferEvidence as E;
use App\Services\Operations\TransferEvidence as T;
$a='0x'.str_repeat('1',40);$b='0x'.str_repeat('2',40);$c='0x'.str_repeat('3',40);$h=str_repeat('a',64);$bh=str_repeat('b',64);
$r=(object)['tx_hash'=>$h,'block_hash'=>$bh,'block_number'=>100,'sender'=>$a,'recipient'=>$b,'amount_units'=>'42','asset'=>'ETH','event_key'=>'native:0','token_address'=>null];
$t=['found'=>true,'chain_id'=>'1','status'=>'confirmed','finalized'=>true,'hash'=>'0x'.$h,'block_hash'=>'0x'.$bh,'block_number'=>100,'from'=>$a,'to'=>$b,'value_wei'=>'42'];
function check($name,$ok){if(!$ok)throw new RuntimeException($name);echo "PASS: $name\n";}
check('native',E::matches($r,$t));
foreach(['finalized'=>false,'block_hash'=>'0x'.$h,'value_wei'=>'43','chain_id'=>'2','status'=>'failed','to'=>$c] as $k=>$v)check('reject '.$k,!E::matches($r,array_replace($t,[$k=>$v])));
$r->asset='USDT';$r->event_key='log:7';$r->token_address=$c;
$t['logs']=[['index'=>7,'address'=>$c,'topics'=>['0x'.T::TOPIC,'0x'.str_pad(substr($a,2),64,'0',STR_PAD_LEFT),'0x'.str_pad(substr($b,2),64,'0',STR_PAD_LEFT)],'data'=>'0x'.str_pad('2a',64,'0',STR_PAD_LEFT)]];
check('indexed token',E::matches($r,$t));$t['logs'][0]['index']=8;check('wrong index',!E::matches($r,$t));
