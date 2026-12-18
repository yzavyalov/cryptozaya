<?php
foreach (['TransferEvidence','RecipientAddress','OutgoingPreflight','TransferForm'] as $c) require __DIR__.'/app/Services/Operations/'.$c.'.php';
use App\Services\Operations\TransferForm;
$address='0x'.str_repeat('a',40);
foreach ([['ETH','0.000000000000000001',true],['ETH','0',false],['ETH','1e2',false],['USDT','1.0000001',false],['USDT','1.000001',true],['TRX','1',false],['ETH','1,2',false]] as [$asset,$amount,$expected]) {
    try { TransferForm::validate('ethereum',$asset,$amount,$address); $actual=true; } catch (InvalidArgumentException) { $actual=false; }
    if ($actual!==$expected) throw new RuntimeException('FAIL');
    echo "PASS: $asset $amount\n";
}
