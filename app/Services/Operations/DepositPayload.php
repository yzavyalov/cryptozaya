<?php
namespace App\Services\Operations;
final class DepositPayload {
 public static function normalize(array $d): array {
  $map=['ETH'=>['ethereum',18],'TRX'=>['tron',6],'USDT (trc20)'=>['tron',6],'USDT (erc20)'=>['ethereum',6],'USDC (erc20)'=>['ethereum',6]];
  $c=$d['currency']??null;$a=$d['amount']??null;$k=$d['transaction_id']??null;$u=$d['user_id']??null;
  if(!is_string($c)||!isset($map[$c])||!is_string($a)||!is_string($k)||!preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D',$k)||!(is_int($u)||is_string($u))||!preg_match('/^[0-9]{1,18}$/D',(string)$u)||(!empty($d['currency_to'])&&$d['currency_to']!==$c)) throw new \InvalidArgumentException('INVALID_PAYLOAD');
  [$n,$p]=$map[$c];
  if(!preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,'.$p.'})?$/D',$a)||($units=TransferEvidence::units($a,$p))===null||$units==='0') throw new \InvalidArgumentException('INVALID_AMOUNT');
  return ['currency'=>$c,'network'=>$n,'amount'=>WalletBalanceSnapshot::decimal($units,$p),'transaction_id'=>$k,'user_id'=>ltrim((string)$u,'0')?:'0'];
 }
}
