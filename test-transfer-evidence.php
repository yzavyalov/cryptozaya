<?php
require __DIR__.'/app/Services/Operations/TransferEvidence.php';
use App\Services\Operations\TransferEvidence as E;
function check($ok,$name){if(!$ok) throw new RuntimeException($name); echo "PASS: $name\n";}
check(E::units('1.000000000000000000',6)==='1000000','exact units');
check(E::units('0.0000001',6)===null,'excess precision');
check(E::decimalHex('1000000000000000000')==='de0b6b3a7640000','large integer');
check(E::tronAddress('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t')==='41a614f803b6fd780986a42c78ec9c7f77e6ded13c','TRON checksum');
check(E::tronAddress('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6u')===null,'bad checksum');
$a=str_repeat('a',40);$b=str_repeat('b',40);$c=str_repeat('c',40);
$l=['address'=>'0x'.$c,'topics'=>['0x'.E::TOPIC,'0x'.str_pad($a,64,'0',STR_PAD_LEFT),'0x'.str_pad($b,64,'0',STR_PAD_LEFT)],'data'=>'0x'.str_pad('f4240',64,'0',STR_PAD_LEFT)];
check(E::tokenLog([$l],$c,$a,$b,'1000000'),'matching event');
check(!E::tokenLog([$l],$c,$a,$b,'1000001'),'wrong amount');
check(!E::tokenLog([$l],$c,$b,$a,'1000000'),'wrong recipient');
check(!E::tokenLog([$l],$a,$a,$b,'1000000'),'wrong contract');
check(!E::tokenLog([$l,$l],$c,$a,$b,'1000000'),'ambiguous duplicate');
check(!E::tokenLog([],$c,$a,$b,'1000000'),'missing event');
