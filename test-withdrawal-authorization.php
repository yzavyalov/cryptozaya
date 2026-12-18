<?php
require __DIR__.'/app/Services/Operations/OutgoingPreflight.php';
require __DIR__.'/app/Services/Operations/WithdrawalAuthorization.php';
use App\Services\Operations\WithdrawalAuthorization as A;
foreach ([['20','100',false],['21','100',true],['19','100',false],['1','4',true],['200000000000000000','1000000000000000000',false],['200000000000000001','1000000000000000000',true]] as [$a,$b,$expected]) {
    if (A::required($a,$b)!==$expected) throw new RuntimeException('Threshold failed');
    echo "PASS: $a / $b\n";
}
