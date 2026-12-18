<?php
namespace App\Console\Commands;
use App\Services\Operations\SandboxCallbackOutbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
final class DeliverSandboxCallbacks extends Command
{
    protected $signature='crypto:deliver-sandbox-callbacks {--apply}';
    protected $description='Inspect callback outbox; deliver only when explicitly enabled';
    public function handle(SandboxCallbackOutbox $service): int
    {
        $this->table(['Status','Count'],DB::table('merchant_sandbox_callback_outbox')->selectRaw('status, count(*) as total')->groupBy('status')->get()->map(fn($r)=>[$r->status,$r->total])->all());
        if (!$this->option('apply')) return 0;
        if (!config('sandbox_callbacks.enabled')) { $this->error('Delivery disabled'); return 1; }
        DB::table('merchant_sandbox_callback_outbox')->where('status','sending')->where('attempts','>=',10)->where('lease_until','<=',now())->update(['status'=>'dead','updated_at'=>now()]);
        $candidates=array_unique(array_merge(array_keys((array)config('sandbox_callbacks.approved_urls',[])),array_keys((array)config('sandbox_callbacks.destinations',[]))));
        $eligible=[];
        foreach ($candidates as $merchantId) {
            if (!ctype_digit((string)$merchantId)) continue;
            try { if (app(\App\Services\Operations\SandboxCallbackSettings::class)->destination((int)$merchantId)) $eligible[]=(int)$merchantId; }
            catch (\Throwable) { /* unavailable configuration */ }
        }
        if (!$eligible) return self::SUCCESS;
        $ids=DB::table('merchant_sandbox_callback_outbox')->whereIn('merchant_id',$eligible)->where('attempts','<',10)->where(function($q){$q->where(fn($q)=>$q->whereIn('status',['pending','retry'])->where('next_attempt_at','<=',now()))->orWhere(fn($q)=>$q->where('status','sending')->where('lease_until','<=',now()));})->orderBy('created_at')->limit(20)->pluck('id');
        foreach($ids as $id) $service->deliver($id);
        return 0;
    }
}
