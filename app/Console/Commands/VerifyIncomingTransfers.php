<?php
namespace App\Console\Commands;
use App\Services\Operations\IncomingVerificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class VerifyIncomingTransfers extends Command
{
    protected $signature='crypto:verify-incoming {--apply : Verify Ethereum and TRON observations}';
    protected $description='Inspect incoming observations without crediting funds';
    public function handle(IncomingVerificationService $service): int
    {
        $this->table(['Network','Status','Count'],DB::table('incoming_transfer_events')->selectRaw('network,status,count(*) as total')->groupBy('network','status')->get()->map(fn($r)=>[$r->network,$r->status,$r->total])->all());
        if (!$this->option('apply')) return self::SUCCESS;
        $errors=0;
        DB::table('incoming_transfer_events')->whereIn('network',['ethereum','tron'])->where('status','observed')->chunkById(50,function($rows)use($service,&$errors){foreach($rows as $row){try{$service->verify($row);}catch(\Throwable){++$errors;$this->warn('Verification unavailable for event '.$row->id);}}});
        return $errors?self::FAILURE:self::SUCCESS;
    }
}
