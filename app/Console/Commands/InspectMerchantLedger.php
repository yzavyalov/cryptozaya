<?php
namespace App\Console\Commands;

use App\Services\Operations\Ledger\MerchantLedgerCheckpoints;
use App\Services\Operations\Ledger\MerchantLedgerPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class InspectMerchantLedger extends Command
{
    protected $signature='merchant:ledger {merchant? : Merchant ID} {--opening-wallet= : Register an opening candidate read} {--compare-wallet= : Register a comparison read} {--approve-opening= : Explicit candidate UUID approval}';
    protected $description='Inspect ledger checkpoints; optionally register read-only work or explicitly approve a reviewed opening';

    public function handle(MerchantLedgerCheckpoints $service): int
    {
        $this->info('Financial ledger: '.(MerchantLedgerPolicy::enabled()?'enabled':'disabled'));
        $this->info('Known movements only; a matching checkpoint does not authorize payouts.');
        $id=$this->argument('merchant')===null?null:(int)$this->argument('merchant');
        $actions=array_filter([$this->option('opening-wallet'),$this->option('compare-wallet'),$this->option('approve-opening')],fn($v)=>$v!==null);
        if (count($actions)>1 || ($actions && (!$id || !MerchantLedgerPolicy::enabled()))) { $this->error('Specify one action, merchant ID and enabled ledger.'); return self::FAILURE; }
        if ($id!==null && !DB::table('merchants')->where('id',$id)->exists()) { $this->error('Merchant unavailable.'); return self::FAILURE; }
        if ($this->option('opening-wallet')!==null) $this->info('Opening candidate request: '.$service->request($id,(int)$this->option('opening-wallet'),'opening'));
        if ($this->option('compare-wallet')!==null) $this->info('Comparison request: '.$service->request($id,(int)$this->option('compare-wallet'),'compare'));
        if ($this->option('approve-opening')!==null) $this->info('Approval: '.$service->approve($id,(string)$this->option('approve-opening')));
        $opens=DB::table('merchant_ledger_openings')->when($id!==null,fn($q)=>$q->where('merchant_id',$id))->orderBy('wallet_id')->limit(200)->get();
        $this->table(['Merchant','Wallet','Network','Opening block','Hash','Method','Units'],$opens->map(fn($r)=>[$r->merchant_id,$r->wallet_id,$r->network,$r->block_number,$r->block_hash,$r->method,$r->opening_units])->all());
        $rows=DB::table('merchant_ledger_checkpoints')->when($id!==null,fn($q)=>$q->where('merchant_id',$id))->orderByDesc('created_at')->limit(50)->get();
        $this->table(['Request','Merchant','Wallet','Kind','State','Block','Hash','Method','Observed / comparison'],
            $rows->map(fn($r)=>[$r->id,$r->merchant_id,$r->wallet_id,$r->kind,$r->state,$r->block_number,$r->block_hash,$r->method,$r->comparison??$r->observed_units])->all());
        $totals=DB::table('merchant_ledger_entries')->when($id!==null,fn($q)=>$q->where('merchant_id',$id))
            ->selectRaw('network,asset,direction,component,COUNT(*) AS total')->groupBy('network','asset','direction','component')->get();
        $this->table(['Network','Asset','Direction','Component','Entries'],$totals->map(fn($r)=>[$r->network,$r->asset,$r->direction,$r->component,$r->total])->all());
        return self::SUCCESS;
    }
}
