<?php
namespace App\Services\Operations;
final class SandboxTransition
{
    public static function decide(string $current,string $target): string
    {
        if (!in_array($target,['successful','cancelled'],true)) return 'conflict';
        if ($current===$target) return 'retry';
        return $current==='created'?'change':'conflict';
    }
}
