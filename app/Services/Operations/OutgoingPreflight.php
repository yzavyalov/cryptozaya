<?php
namespace App\Services\Operations;

use App\Services\Ethereum\EthereumService;
use App\Services\Tron\TronService;
use RuntimeException;

final class OutgoingPreflight
{
    public static function integer(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[0-9]{1,78}$/D', $value)) throw new RuntimeException('Invalid balance or fee evidence.');
        return ltrim($value, '0') ?: '0';
    }

    public static function add(string $a, string $b): string
    {
        $a = strrev(self::integer($a)); $b = strrev(self::integer($b));
        $carry = 0; $out = '';
        for ($i=0; $i<max(strlen($a),strlen($b)) || $carry; $i++) {
            $n = (int)($a[$i] ?? '0') + (int)($b[$i] ?? '0') + $carry;
            $out .= (string)($n % 10); $carry = intdiv($n,10);
        }
        return strrev($out);
    }

    public static function sufficient(string $balance, string $required): bool
    {
        $balance=self::integer($balance); $required=self::integer($required);
        return strlen($balance)>strlen($required) || (strlen($balance)===strlen($required) && strcmp($balance,$required)>=0);
    }

    public static function checkFunds(string $amount, string $assetBalance, string $nativeBalance, string $fee, bool $native): void
    {
        if (self::integer($amount)==='0' || self::integer($fee)==='0') throw new RuntimeException('Invalid amount or fee.');
        if (!self::sufficient($assetBalance,$amount) || !self::sufficient($nativeBalance,$native ? self::add($amount,$fee) : $fee)) throw new RuntimeException('Insufficient funds for amount or network fee.');
    }

    /** Exact, read-only quote. No send and no mutation. */
    public function quote(string $network,string $asset,string $from,string $to,string $amount): array
    {
        TransferForm::validate($network,$asset,$amount,$to);
        if (RecipientAddress::canonical($network,$from) === null) throw new RuntimeException('Invalid sender address.');
        $units=TransferEvidence::units($amount,$asset==='ETH'?18:6);
        if ($network==='ethereum') {
            $service=app(EthereumService::class);
            $native=self::integer($service->getETHBalance($from)['balance_wei'] ?? null);
            $balance=$asset==='ETH'?$native:self::integer($service->erc20Balance($asset,$from));
            $estimate=$service->estimateFee($asset,$from,$to,$amount);
            $fee=self::integer($estimate['data']['estimatedFee'] ?? null);
        } else {
            $estimate=app(TronService::class)->preflight($asset,$from,$to,$amount);
            $balance=self::integer($estimate['asset_units']??null);
            $native=self::integer($estimate['native_units']??null);
            $fee=self::integer($estimate['fee_units']??null);
        }
        return self::describe($network,$asset,$units,$balance,$native,$fee);
    }

    public static function describe(string $network,string $asset,string $units,string $balance,string $native,string $fee): array
    {
        $supported=['ethereum'=>['ETH','USDT','USDC'],'tron'=>['TRX','USDT']];
        if (!in_array($asset,$supported[$network]??[],true)) throw new RuntimeException('Unsupported transfer.');
        $units=self::integer($units);
        $balance=self::integer($balance);
        $native=self::integer($native);
        $fee=self::integer($fee);
        if ($units==='0'||$fee==='0') throw new RuntimeException('Invalid amount or fee.');
        $nativeAsset=$network==='ethereum'?'ETH':'TRX';
        $nativeDecimals=$network==='ethereum'?18:6;
        $assetDecimals=$asset==='ETH'?18:6;
        $nativeRequired=$asset===$nativeAsset?self::add($units,$fee):$fee;
        return [
            'amount_units'=>$units,'asset_units'=>$balance,'native_units'=>$native,'fee_units'=>$fee,
            'fee'=>WalletBalanceSnapshot::decimal($fee,$nativeDecimals),
            'native'=>$nativeAsset,'asset'=>$asset,
            'amount'=>WalletBalanceSnapshot::decimal($units,$assetDecimals),
            'asset_balance'=>WalletBalanceSnapshot::decimal($balance,$assetDecimals),
            'native_balance'=>WalletBalanceSnapshot::decimal($native,$nativeDecimals),
            'native_required'=>WalletBalanceSnapshot::decimal($nativeRequired,$nativeDecimals),
            'sufficient'=>self::sufficient($balance,$units)&&self::sufficient($native,$nativeRequired),
            'kind'=>$network==='tron'?'Conservative reserve':'Estimated network fee',
        ];
    }

    public function check(string $network,string $asset,string $from,string $to,string $amount): string
    {
        $quote=$this->quote($network,$asset,$from,$to,$amount);
        self::checkFunds($quote['amount_units'],$quote['asset_units'],$quote['native_units'],$quote['fee_units'],$asset===$quote['native']);
        return $quote['asset_units'];
    }
}
