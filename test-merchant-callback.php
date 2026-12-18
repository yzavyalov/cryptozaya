<?php
require __DIR__.'/app/Services/Operations/MerchantCallbackOutbox.php';
use App\Services\Operations\MerchantCallbackOutbox as O;
function check(bool $ok,string $label): void { if (!$ok) throw new RuntimeException($label); echo "PASS: $label\n"; }
$key=str_repeat('a',64); $id='example'; $ts='123'; $body='{"amount":"1"}';
$s=O::signature($key,$id,$ts,$body);
check($s===hash_hmac('sha256',"example\n123\n".$body,$key),'signature');
check($s!==O::signature($key,$id,$ts,$body.' '),'body tampering');
check($s!==O::signature($key,'other',$ts,$body),'event identity');
check($s!==O::signature($key,$id,'124',$body),'timestamp');
foreach(['127.0.0.1','10.0.0.1','169.254.169.254','192.168.1.1','100.64.0.1','::1'] as $ip) check(!O::publicIp($ip),'reject '.$ip);
check(O::publicIp('8.8.8.8'),'public IPv4');
