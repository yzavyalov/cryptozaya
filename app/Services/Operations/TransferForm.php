<?php
namespace App\Services\Operations;
final class TransferForm
{
    public static function validate(string $network,string $asset,string $amount,string $to): void
    {
        $allowed=['ethereum'=>['ETH','USDT','USDC'],'tron'=>['TRX','USDT']];
        if (!in_array($asset,$allowed[$network]??[],true)) throw new \InvalidArgumentException('Unsupported asset.');
        $decimals=$asset==='ETH'?18:6;
        if (!preg_match('/^[0-9]{1,18}(?:\.[0-9]{1,'.$decimals.'})?$/D',$amount) || !preg_match('/[1-9]/',$amount)) throw new \InvalidArgumentException('Invalid amount or precision.');
        if (RecipientAddress::canonical($network,$to)===null) throw new \InvalidArgumentException('Invalid recipient address.');
        if ($network==='tron' && !OutgoingPreflight::sufficient('9007199254740991',TransferEvidence::units($amount,6))) throw new \InvalidArgumentException('Amount outside supported range.');
    }
}
