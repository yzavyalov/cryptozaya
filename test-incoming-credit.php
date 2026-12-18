<?php
require __DIR__.'/app/Services/Operations/TransferEvidence.php';
require __DIR__.'/app/Services/Operations/IncomingCreditService.php';
use App\Services\Operations\IncomingCreditService as C;
function check(bool $ok,string $name): void { if (!$ok) throw new RuntimeException($name); echo "PASS: $name\n"; }
$a='0x'.str_repeat('ab',20);
check(C::addressMatches('ethereum',$a,'0x'.str_repeat('AB',20)),'ETH case normalization');
check(!C::addressMatches('ethereum',$a,'0x'.str_repeat('cd',20)),'wrong recipient');
$t='TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
check(C::addressMatches('tron',$t,$t),'TRON exact address');
check(!C::addressMatches('tron',$t,strtolower($t)),'TRON case sensitivity');
$e=(object)['asset'=>'ETH','decimals'=>18,'amount_units'=>'1000000000000000001'];
check(C::amountMatches($e,'1.000000000000000001'),'exact ETH amount');
check(!C::amountMatches($e,'1.00000000'),'reject rounded amount');
$e=(object)['asset'=>'USDT','decimals'=>6,'amount_units'=>'1000001'];
check(C::amountMatches($e,'1.00000100'),'exact token amount');
check(!C::amountMatches($e,'1.000002'),'reject wrong amount');
