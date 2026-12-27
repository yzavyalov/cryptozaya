<?php

namespace App\Services\Operations\Sweep;

use App\Services\Operations\OutgoingPreflight;
use RuntimeException;

/** Non-negative arbitrary-precision arithmetic, no floats. */
final class ExactUnits
{
    public static function add(string $a, string $b): string
    {
        return OutgoingPreflight::integer(OutgoingPreflight::add($a, $b));
    }

    public static function deficit(string $required, string $available): string
    {
        $required = OutgoingPreflight::integer($required);
        $available = OutgoingPreflight::integer($available);
        if (OutgoingPreflight::sufficient($available, $required)) return '0';

        $a = strrev($required);
        $b = strrev($available);
        $borrow = 0;
        $result = '';
        for ($i = 0; $i < strlen($a); ++$i) {
            $digit = (int) $a[$i] - (int) ($b[$i] ?? '0') - $borrow;
            $borrow = $digit < 0 ? 1 : 0;
            $result .= (string) ($digit + 10 * $borrow);
        }
        if ($borrow !== 0) throw new RuntimeException('Invalid deficit calculation.');
        return OutgoingPreflight::integer(strrev($result));
    }
}
