<?php
require __DIR__.'/app/Services/Operations/TransferEvidence.php';
require __DIR__.'/app/Services/Operations/TronIncomingEvidence.php';
use App\Services\Operations\TransferEvidence as T;
use App\Services\Operations\TronIncomingEvidence as E;
$a='TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';$b='T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb';$h=str_repeat('a',64);$bh=str_repeat('b',64);
$r=(object)['network'=>'tron','tx_hash'=>$h,'block_hash'=>$bh,'block_number'=>100,'sender'=>$a,'recipient'=>$b,'amount_units'=>'42','decimals'=>6,'asset'=>'TRX','event_key'=>'native:0','token_address'=>null];
$t=['txID'=>$h,'ret'=>[['contractRet'=>'SUCCESS']],'raw_data'=>['contract'=>[['type'=>'TransferContract','parameter'=>['value'=>['owner_address'=>T::tronAddress($a),'to_address'=>T::tronAddress($b),'amount'=>42]]]]]];
$i=['id'=>$h,'blockNumber'=>100];$block=['blockID'=>$bh,'block_header'=>['raw_data'=>['number'=>100]],'transactions'=>[['txID'=>$h]]];
function check($name,$ok){if(!$ok)throw new RuntimeException($name);echo "PASS: $name\n";}
check('native TRX',E::matches($r,$t,$i,$block));
check('wrong block',!E::matches($r,$t,$i,array_replace($block,['blockID'=>$h])));
check('missing membership',!E::matches($r,$t,$i,array_replace($block,['transactions'=>[]])));
check('failed receipt',!E::matches($r,$t,$i+['result'=>'FAILED'],$block));
$r->amount_units='43';check('wrong amount',!E::matches($r,$t,$i,$block));$r->amount_units='42';
$r->asset='USDT';$r->token_address=$a;$r->event_key='log:1';
$l=['address'=>substr(T::tronAddress($a),2),'topics'=>[T::TOPIC,str_pad(substr(T::tronAddress($a),2),64,'0',STR_PAD_LEFT),str_pad(substr(T::tronAddress($b),2),64,'0',STR_PAD_LEFT)],'data'=>str_pad('2a',64,'0',STR_PAD_LEFT)];
$i['receipt']=['result'=>'SUCCESS'];$i['log']=[$l,$l];
check('indexed TRC20 including identical events',E::matches($r,$t,$i,$block));
$r->event_key='log:2';check('missing index',!E::matches($r,$t,$i,$block));$r->event_key='log:1';
$i['log'][1]['address']=str_repeat('0',40);check('wrong contract',!E::matches($r,$t,$i,$block));
