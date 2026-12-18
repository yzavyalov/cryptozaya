<?php
namespace App\Console\Commands;
use App\Services\Operations\IncomingCreditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
final class CreditIncomingTransfer extends Command
{
    protected $signature='crypto:credit-incoming {--event=} {--merchant-transaction=} {--apply}';
    protected $description='Inspect incoming credits; explicit reviewed event only for writes';
    public function handle(IncomingCreditService $service): int
    {
        $this->table(['Status','Count'],DB::table('incoming_transfer_events')->selectRaw('status,count(*) as total')->groupBy('status')->get()->map(fn($r)=>[$r->status,$r->total])->all());
        if (!$this->option('apply')) return self::SUCCESS;
        $id=filter_var($this->option('event'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $raw=$this->option('merchant-transaction');
        $tx=$raw===null?null:filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$id || $tx===false) { $this->error('Valid explicit event required'); return self::FAILURE; }
        try { $this->info($service->credit($id,$tx)); return self::SUCCESS; }
        catch (\Throwable) { $this->error('Credit refused or unavailable; review event and database'); return self::FAILURE; }
    }
}
