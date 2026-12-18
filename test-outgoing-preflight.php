<?php
require __DIR__.'/app/Services/Operations/OutgoingPreflight.php';
use App\Services\Operations\OutgoingPreflight as P;
function test($name,$fn,$reject=false) { try {$fn();} catch (RuntimeException $e) {if ($reject) {echo "PASS: $name\n";return;} throw $e;} if ($reject) throw new RuntimeException("Expected rejection: $name"); echo "PASS: $name\n"; }
test('native exact boundary',fn()=>P::checkFunds('100','110','110','10',true));
test('native fee shortage',fn()=>P::checkFunds('100','109','109','10',true),true);
test('token exact boundary',fn()=>P::checkFunds('100','100','10','10',false));
test('token shortage',fn()=>P::checkFunds('100','99','10','10',false),true);
test('token fee shortage',fn()=>P::checkFunds('100','100','9','10',false),true);
test('float rejected',fn()=>P::integer(1.0),true);
test('missing fee rejected',fn()=>P::checkFunds('1','1','1','0',false),true);
test('large exact sum',function(){if(P::add('999999999999999999999999','1')!=='1000000000000000000000000')throw new RuntimeException('sum');});
