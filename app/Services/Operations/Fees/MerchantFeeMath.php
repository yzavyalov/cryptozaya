<?php

namespace App\Services\Operations\Fees;

use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\Sweep\ExactUnits;
use InvalidArgumentException;

/** Exactly 50 basis points = 1/200. No floats or platform integer overflow. */
final class MerchantFeeMath
{
    public const RATE_BPS = 50;

    public static function calculate(string $units, int $carry=0): array
    {
        $units=OutgoingPreflight::integer($units);
        if ($carry<0 || $carry>=200) throw new InvalidArgumentException('Invalid fee carry.');
        $r=0; $quotient='';
        foreach (str_split($units) as $digit) {
            $n=$r*10+(int)$digit;
            $quotient.=(string)intdiv($n,200);
            $r=$n%200;
        }
        $fee=ltrim($quotient,'0')?:'0';
        $r+=$carry;
        if ($r>=200) {
            $fee=ExactUnits::add($fee,'1');
            $r-=200;
        }
        return ['fee_units'=>$fee,'remainder'=>$r];
    }
}
