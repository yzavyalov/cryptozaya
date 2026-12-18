<?php

namespace App\Console\Commands;

use App\Services\Operations\OutgoingReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileOutgoingTransfers extends Command
{
    protected $signature = 'crypto:reconcile-outgoing {--apply : Query blockchain and update submitted operations}';
    protected $description = 'Inspect outgoing operations; reconcile only when explicitly requested';

    public function handle(OutgoingReconciliationService $service): int
    {
        $counts = DB::table('outgoing_transfer_attempts')->selectRaw('status, count(*) as total')->groupBy('status')->get();
        $this->table(['Status','Count'], $counts->map(fn ($r) => [$r->status,$r->total])->all());
        if (!$this->option('apply')) return self::SUCCESS;
        $errors = 0;
        DB::table('outgoing_transfer_attempts')->where('status','submitted')->whereNotNull('tx_hash')->chunkById(50, function ($rows) use ($service, &$errors) {
            foreach ($rows as $row) {
                try { $service->reconcile($row); }
                catch (\Throwable $e) { ++$errors; $this->warn('Reconciliation unavailable for operation '.$row->id); }
            }
        });
        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
