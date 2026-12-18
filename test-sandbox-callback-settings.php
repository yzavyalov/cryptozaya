<?php
require __DIR__.'/app/Services/Operations/SandboxCallbackSettings.php';
use App\Services\Operations\SandboxCallbackSettings as S;
$valid='https://test.example.com/callback';
foreach ([$valid,'https://api-test.example.com:443/hook'] as $url) {
    if (!S::validUrl($url)) throw new RuntimeException('Rejected valid URL');
}
foreach (['http://test.example.com','https://127.0.0.1','https://test.example.com:444/x','https://foo@bar.example.com','https://test.example.com#x','https://test.example.com?x=1','https://test.example.com\\evil','https://test.example.com /x','https://-test.example.com','https://test.example.com.'] as $url) {
    if (S::validUrl($url)) throw new RuntimeException('Accepted invalid URL: '.$url);
}
if (!S::approved($valid,$valid)||S::approved($valid,null)||S::approved($valid,$valid.'/')||!S::validSecret(str_repeat('a',64))||S::validSecret('short')) throw new RuntimeException('Invalid approval or secret handling');
echo "PASS: HTTPS callback URL restrictions, exact approval, secret format\n";
