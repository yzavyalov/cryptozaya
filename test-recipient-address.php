<?php
require __DIR__.'/app/Services/Operations/TransferEvidence.php';
require __DIR__.'/app/Services/Operations/RecipientAddress.php';
use App\Services\Operations\RecipientAddress as R;
$a='0x'.str_repeat('Ab',20); $t='TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
foreach (['ETH canonical'=>R::key('ethereum',$a)===R::key('ethereum',strtolower($a)),'TRON preserved'=>R::canonical('tron',$t)===$t,'TRON wrong case'=>R::canonical('tron',strtolower($t))===null,'wrong network'=>R::canonical('ethereum',$t)===null,'zero ETH'=>R::canonical('ethereum','0x'.str_repeat('0',40))===null] as $name=>$ok) {if(!$ok) throw new RuntimeException($name); echo "PASS: $name\n";}
