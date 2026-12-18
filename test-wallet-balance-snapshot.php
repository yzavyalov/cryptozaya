<?php
require __DIR__.'/app/Services/Operations/OutgoingPreflight.php';
require __DIR__.'/app/Services/Operations/WalletBalanceSnapshot.php';
use App\Services\Operations\WalletBalanceSnapshot as S;
foreach ([['0',6,'0'],['1',18,'0.000000000000000001'],['1000000',6,'1'],['123456789012345678901',18,'123.456789012345678901']] as [$raw,$d,$expected]) {
    if (S::decimal($raw,$d)!==$expected) throw new RuntimeException('Wrong decimal');
    echo "PASS: $raw / $d\n";
}
foreach ([null,0,1.5,'-1','1e6',''] as $raw) {
    try { S::decimal($raw,6); } catch (RuntimeException) { echo 'PASS: reject '.json_encode($raw).PHP_EOL; continue; }
    throw new RuntimeException('Invalid balance accepted');
}
