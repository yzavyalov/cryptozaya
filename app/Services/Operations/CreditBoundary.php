<?php
namespace App\Services\Operations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
final class CreditBoundary {
    public static function allows(string $network, int $block, ?int $first): bool {
        return in_array($network,['tron','ethereum'],true) && $first!==null && $first>0 && $block >= $first;
    }
    public static function assertAllowed(object $event): void {
        $row=DB::table('crypto_scan_boundaries')->where('network',$event->network)->lockForUpdate()->first();
        if (!self::allows($event->network,(int)$event->block_number,$row ? (int)$row->first_credit_block : null)) throw new RuntimeException('Historical event or missing credit boundary');
    }
}
