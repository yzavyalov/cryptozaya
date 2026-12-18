<?php
require __DIR__.'/app/Services/Operations/CreditBoundary.php';
use App\Services\Operations\CreditBoundary as B;
foreach ([['tron',100,null,false],['tron',99,100,false],['tron',100,100,true],['ethereum',101,100,true],['unknown',101,100,false],['ethereum',101,0,false]] as [$n,$b,$f,$expected]) {
    if(B::allows($n,$b,$f)!==$expected) throw new RuntimeException('Boundary test failed');
}
echo "PASS: missing boundary, historical block, inclusive boundary, future block, unknown network, invalid boundary\n";
