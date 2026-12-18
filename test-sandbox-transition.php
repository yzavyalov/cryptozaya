<?php
require __DIR__.'/app/Services/Operations/SandboxTransition.php';
require __DIR__.'/app/Services/Operations/SandboxCallbackOutbox.php';
use App\Services\Operations\SandboxTransition;
use App\Services\Operations\SandboxCallbackOutbox;
foreach ([['created','successful','change'],['created','cancelled','change'],['successful','successful','retry'],['cancelled','cancelled','retry'],['successful','cancelled','conflict'],['cancelled','successful','conflict'],['created','unknown','conflict'],['unknown','successful','conflict']] as [$a,$b,$expected]) {
    if (SandboxTransition::decide($a,$b)!==$expected) throw new RuntimeException('Transition failed');
    echo "PASS: $a -> $b ($expected)\n";
}
$body='{"sandbox":true}'; $key=str_repeat('a',64);
if (SandboxCallbackOutbox::signature($key,'id','123',$body)!==hash_hmac('sha256',"id\n123\n".$body,$key)) throw new RuntimeException('Signature failed');
foreach (['127.0.0.1','10.0.0.1','169.254.169.254','::1'] as $ip) if (SandboxCallbackOutbox::publicIp($ip)) throw new RuntimeException('Private IP accepted');
echo "PASS: signature and private IP rejection\n";
