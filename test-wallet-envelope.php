<?php
// Standalone test, no Laravel boot or real keys.
function config($name) { return $GLOBALS['testSecret']; }
require __DIR__.'/app/Services/EncodeService.php';
use App\Services\EncodeService;
function check($ok) { if (!$ok) throw new RuntimeException('FAIL'); }
function reject($fn) { try { $fn(); } catch (RuntimeException $e) { return; } throw new LogicException('Expected rejection'); }
$GLOBALS['testSecret'] = bin2hex(random_bytes(32));
$plain = 'synthetic wallet envelope';
$iv = random_bytes(16);
$legacy = base64_encode($iv.openssl_encrypt($plain,'aes-256-cbc',substr(hash('sha256',$GLOBALS['testSecret']),0,32),OPENSSL_RAW_DATA,$iv));
check(EncodeService::decrypte($legacy) === $plain);
$v2 = EncodeService::encrypte($plain);
check(EncodeService::decrypte($v2) === $plain);
check($v2 !== EncodeService::encrypte($plain));
$data = base64_decode(substr($v2,3)); $data[15] = chr(ord($data[15]) ^ 1);
reject(fn()=>EncodeService::decrypte('v2:'.base64_encode($data)));
reject(fn()=>EncodeService::decrypte('invalid!'));
$GLOBALS['testSecret'] = 'wrong synthetic key';
reject(fn()=>EncodeService::decrypte($v2));
$GLOBALS['testSecret'] = '';
reject(fn()=>EncodeService::encrypte($plain));
echo "PASS: legacy CBC, GCM roundtrip, random IV, tampering, malformed input, wrong key, missing key\n";
