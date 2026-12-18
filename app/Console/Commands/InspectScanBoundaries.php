<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
final class InspectScanBoundaries extends Command {
    protected $signature='crypto:scan-boundaries';
    protected $description='Read-only scan boundary and historical event diagnostics';
    public function handle(): int {
        $rows=[];
        foreach (['ethereum','tron'] as $network) {
            $first=DB::table('crypto_scan_boundaries')->where('network',$network)->value('first_credit_block');
            $q=DB::table('incoming_transfer_events')->where('network',$network);
            $rows[]=[$network,$first??'NOT SET', (clone $q)->count(),$first===null?'blocked':(clone $q)->where('block_number','<',$first)->count()];
        }
        $this->table(['Network','First credit block','Events','Historical events'],$rows);
        return self::SUCCESS;
    }
}
