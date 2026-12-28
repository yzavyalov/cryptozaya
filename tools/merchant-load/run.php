<?php

// Dedicated local CLI benchmark only. No production artisan workers or migrations.
if (PHP_SAPI !== 'cli') {http_response_code(404);exit(1);}

use App\Services\Operations\MerchantDepositProgress;
use App\Queue\MerchantDatabaseQueue;
use App\Services\Operations\Processing\MerchantProcessingTasks;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

const LOAD_DB='cryptozayaload10b';
const LOAD_USER='cz_load_10b';

function check(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function envSet(string $name,string $value): void
{
    putenv($name.'='.$value);
    $_ENV[$name]=$value;$_SERVER[$name]=$value;
}
function clockSeconds(): float {return hrtime(true)/1e9;}
function control(): object
{
    return DB::table('cz_load_control')->where('id',1)->first()
        ?? throw new RuntimeException('Missing benchmark control row');
}
function changeControl(array $values): void
{
    DB::table('cz_load_control')->where('id',1)->update($values);
}
function bootLoad(): void
{
    $password=getenv('CZ_LOAD10B_PASSWORD');
    check(is_string($password) && preg_match('/^[a-f0-9]{48}$/D',$password)===1,'Set CZ_LOAD10B_PASSWORD to the dedicated 48-character hex password');
    check(extension_loaded('pdo_mysql'),'pdo_mysql is required');
    $port=getenv('CZ_LOAD10B_PORT')?:'3306';
    check(ctype_digit($port) && (int)$port>=1 && (int)$port<=65535,'Invalid local DB port');
    $envFile='.env.cz-load10b-absent-'.bin2hex(random_bytes(16));
    $cache=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cz-load10b-config-'.bin2hex(random_bytes(16)).'.php';
    foreach ([
        'APP_ENV'=>'testing','APP_DEBUG'=>'false','APP_KEY'=>'base64:'.base64_encode(str_repeat('L',32)),
        'APP_CONFIG_CACHE'=>$cache,'APP_MAINTENANCE_DRIVER'=>'file',
        'DB_CONNECTION'=>'mysql','DB_HOST'=>'127.0.0.1','DB_PORT'=>$port,
        'DB_DATABASE'=>LOAD_DB,'DB_USERNAME'=>LOAD_USER,'DB_PASSWORD'=>$password,'DB_URL'=>'','DB_SOCKET'=>'',
        'DB_QUEUE_CONNECTION'=>'','QUEUE_CONNECTION'=>'sync','CACHE_STORE'=>'array',
        'SESSION_DRIVER'=>'array','MAIL_MAILER'=>'array','LOG_CHANNEL'=>'stderr',
        'TELESCOPE_ENABLED'=>'false','PULSE_ENABLED'=>'false','NIGHTWATCH_ENABLED'=>'false',
    ] as $key=>$value) envSet($key,$value);

    $root=dirname(__DIR__,2);
    require $root.'/vendor/autoload.php';
    $app=require $root.'/bootstrap/app.php';
    $app->loadEnvironmentFrom($envFile);
    check(!$app->configurationIsCached(),'Unexpected cached configuration');
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    $db=['driver'=>'mysql','host'=>'127.0.0.1','port'=>(int)$port,'database'=>LOAD_DB,
        'username'=>LOAD_USER,'password'=>$password,'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci',
        'prefix'=>'','prefix_indexes'=>true,'strict'=>true,'engine'=>'InnoDB','url'=>null,'unix_socket'=>'','options'=>[]];

    // Replace connection registry, not merely the default.
    config(['database.connections'=>['load10b'=>$db],'database.default'=>'load10b',
        'queue.default'=>'sync','queue.connections.merchant-processing'=>[
            'driver'=>'merchant-database','connection'=>null,'table'=>'jobs','queue'=>'merchant-processing','retry_after'=>180,'after_commit'=>false,
        ],
        'queue.failed.driver'=>'null','cache.default'=>'array',
        'merchant_callbacks.enabled'=>false,'merchant_callbacks.destinations'=>[],
        'sandbox_callbacks.enabled'=>false,'merchant_payment_links.enabled'=>false,'merchant_checkout.enabled'=>false,
        'merchant_sandbox_checkout.enabled'=>false,
        'services.tron.grid_key'=>null,'services.ethereum.url'=>'https://ethereum.invalid','services.ethereum.secret'=>str_repeat('a',64),
    ]);
    // Reset every merchant switch, including flags introduced in previous stages.
    foreach (config('merchant_processing',[]) as $key=>$value) {
        if (is_bool($value)) config(['merchant_processing.'.$key=>false]);
    }
    foreach (['sweep_planning','sweep_execution','sweep_broadcast','fee_accrual','fee_planning','fee_execution','fee_broadcast',
        'funding_planning','funding_execution','funding_broadcast','balance_refresh','payout_reservations','financial_ledger',
        'payout_intake','payout_execution','payout_broadcast'] as $key) config(['merchant_processing.'.$key=>false]);
    config(['merchant_processing.enabled'=>true,'merchant_processing.credit_deposits'=>true]);
    Http::fake(['*'=>Http::response([],503)]);
    Http::preventStrayRequests();
    DB::purge('load10b');DB::setDefaultConnection('load10b');
    $row=DB::selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account, VERSION() AS version');
    check($row->db===LOAD_DB && str_starts_with($row->account,LOAD_USER.'@'),'Unexpected database/account');
    check(str_contains(strtolower($row->version),'mariadb'),'MariaDB required for this benchmark');
    // The test account must have database-local grants only, not global privileges or role grants.
    $grants=DB::select('SHOW GRANTS');
    foreach ($grants as $grant) {
        $line=(string)array_values((array)$grant)[0];
        $upper=strtoupper($line);
        check((str_starts_with($upper,'GRANT USAGE ON *.* TO ') || preg_match('/^GRANT (?:ALL PRIVILEGES|ALL) ON `?'.LOAD_DB.'`?\.\* TO /iD',$line))
            && !str_contains($upper,'WITH GRANT OPTION'),'Dedicated account has unexpected grants');
    }
    DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
    require __DIR__.'/Fixture.php';
}

function initialize(string $run): void
{
    check((int)DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE()')->n===0,
        'Benchmark schema must be EMPTY. No existing table will be dropped.');
    MerchantLoadFixture::schema();
    Schema::create('cz_load_control',function($t){
        $t->id();$t->string('run',64);$t->boolean('stop')->default(false);$t->boolean('crash_ready')->default(false);
    });
    Schema::create('cz_load_workers',function($t){
        $t->string('slot',32)->primary();$t->unsignedInteger('pid');$t->unsignedInteger('processed')->default(0);
        $t->unsignedInteger('lock_retries')->default(0);$t->boolean('finished')->default(false);
        $t->unsignedInteger('pop_transport_retries')->default(0);
        $t->unsignedInteger('ack_transport_retries')->default(0);
    });
    DB::table('cz_load_control')->insert(['id'=>1,'run'=>$run]);
    $bad=DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' AND engine<>'InnoDB'");
    check((int)$bad->n===0,'All load tables must use InnoDB');
}

function worker(string $run,string $slot,?int $crashEvent): void
{
    check(hash_equals(control()->run,$run) && preg_match('/^[a-z0-9-]{1,32}$/D',$slot)===1,'Wrong benchmark run/slot');
    DB::table('cz_load_workers')->insert(['slot'=>$slot,'pid'=>getmypid()]);
    if ($crashEvent!==null) {
        // Halt at the genuine committed credit transaction, before the task/job acknowledgement.
        Event::listen(TransactionCommitted::class,function(TransactionCommitted $event) use ($crashEvent) {
            if ($event->connection->transactionLevel()!==0) return;
            if (!DB::table('incoming_transfer_credits')->where('incoming_transfer_event_id',$crashEvent)->exists()) return;
            if (!DB::table('merchant_processing_tasks')->where('kind','credit_deposit')->where('subject_id',(string)$crashEvent)->where('state','running')->exists()) return;
            changeControl(['crash_ready'=>true]);
            // Parent must terminate this process; never hang forever.
            $end=clockSeconds()+40;
            while (clockSeconds()<$end) usleep(100000);
            throw new RuntimeException('Crash injection parent did not terminate worker');
        });
    }
    $queues=['merchant-credit-tron','merchant-credit-ethereum'];
    if (crc32($slot)%2) $queues=array_reverse($queues);
    $connection=Queue::connection('merchant-processing');
    check($connection instanceof MerchantDatabaseQueue,'Expected production merchant database transport');
    $deadline=clockSeconds()+180;
    while (clockSeconds()<$deadline) {
        $didWork=false;
        foreach ($queues as $queue) {
            try {$job=$connection->pop($queue);}
            catch (QueryException $e) {
                if (!in_array((int)($e->errorInfo[1]??0),[1205,1213],true)) throw $e;
                DB::table('cz_load_workers')->where('slot',$slot)->increment('lock_retries');
                usleep(random_int(10000,50000));continue;
            }
            if (!$job) continue;
            $didWork=true;
            $job->fire();
            check($job->isDeleted(),'Database job was not acknowledged');
            DB::table('cz_load_workers')->where('slot',$slot)->increment('processed');
        }
        if (!$didWork) {
            if ((bool)control()->stop) {
                check(Http::recorded()->count()===0,'Unexpected HTTP request in benchmark worker');
                DB::table('cz_load_workers')->where('slot',$slot)->update([
                    'finished'=>true,
                    'pop_transport_retries'=>$connection->popLockRetryCount(),
                    'ack_transport_retries'=>$connection->ackLockRetryCount(),
                ]);
                return;
            }
            usleep(50000);
        }
    }
    throw new RuntimeException('Worker time limit exceeded');
}

/** Separate PHP processes, no shared DB connection or shell interpolation. */
final class WorkerPool
{
    private array $processes=[];
    public function start(string $run,string $slot,?int $crashEvent=null): void
    {
        $cmd=[PHP_BINARY,__FILE__,'worker',$run,$slot];
        if ($crashEvent!==null) $cmd[]=(string)$crashEvent;
        $log=tempnam(sys_get_temp_dir(),'cz10b-');
        check(is_string($log),'Cannot allocate worker log');
        $proc=proc_open($cmd,[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,null,null,['bypass_shell'=>true]);
        check(is_resource($proc),'Cannot launch benchmark worker');
        fclose($pipes[0]);$this->processes[$slot]=['proc'=>$proc,'log'=>$log];
    }
    public function assertRunning(): void
    {
        foreach ($this->processes as $slot=>$p) {
            $s=proc_get_status($p['proc']);
            if (!$s['running']) throw new RuntimeException('Worker '.$slot.' exited early; log: '.$p['log']);
        }
    }
    public function waitReady(array $slots): void
    {
        $end=clockSeconds()+20;
        while (clockSeconds()<$end) {
            $this->assertRunning();
            if (DB::table('cz_load_workers')->whereIn('slot',$slots)->count()===count($slots)) return;
            usleep(50000);
        }
        throw new RuntimeException('Worker readiness timeout');
    }
    public function stopOne(string $slot,bool $kill=false): void
    {
        $p=$this->processes[$slot];
        if ($kill) {
            check(proc_get_status($p['proc'])['running'],'Crash worker already stopped');
            proc_terminate($p['proc'],9);
        }
        $end=clockSeconds()+12;
        do {
            $status=proc_get_status($p['proc']);
            if (!$status['running']) break;
            usleep(50000);
        } while (clockSeconds()<$end);
        check(!$status['running'],'Worker did not exit: '.$slot);
        if (!$kill) check((bool)DB::table('cz_load_workers')->where('slot',$slot)->value('finished'),'Worker failed; log: '.$p['log']);
        proc_close($p['proc']);unset($this->processes[$slot]);
        if (!$kill) @unlink($p['log']);
        else echo "Crash worker terminated: {$slot}\n";
    }
    public function finish(): void
    {
        changeControl(['stop'=>true]);
        foreach (array_keys($this->processes) as $slot) $this->stopOne($slot);
    }
    public function abort(): void
    {
        foreach ($this->processes as $slot=>$p) {
            if (proc_get_status($p['proc'])['running']) proc_terminate($p['proc'],9);
            proc_close($p['proc']); echo "Worker diagnostic log: {$p['log']}\n";
        }
        $this->processes=[];
    }
}

function enqueueDue(): void
{
    $tasks=app(MerchantProcessingTasks::class);
    $tasks->discover(200);$tasks->dispatch(300);
}
function countDone(): int
{
    return DB::table('merchant_processing_tasks')->where('kind','credit_deposit')->where('state','done')->count();
}
function verifyOrders(array $expected,int $totalReceipts,int $totalConfirmed): void
{
    check(DB::table('incoming_transfer_events')->where('status','credited')->count()===$totalReceipts,'Not all events credited');
    check(DB::table('incoming_transfer_credits')->count()===$totalReceipts,'Credit count mismatch');
    check(countDone()===$totalReceipts,'Task count mismatch');
    check(DB::table('merchant_processing_tasks')->count()===$totalReceipts,'Unexpected duplicate or task kind');
    check(DB::table('merchant_callback_outbox')->where('event','deposit.received')->count()===$totalReceipts,'Receipt callback mismatch');
    check(DB::table('merchant_callback_outbox')->where('event','deposit.confirmed')->count()===$totalConfirmed,'Confirmed callback mismatch');
    check(DB::table('jobs')->count()===0,'Database queue not empty');
    check(DB::table('outgoing_transfer_attempts')->count()===0,'Unexpected outgoing operation');
    foreach ($expected as $id=>$units) {
        $tx=DB::table('merchant_transactions')->where('id',$id)->first();
        $p=MerchantDepositProgress::units($tx,'USDT',null);
        check($p['received_units']===(string)$units && $p['receipt_count']===2,'Incorrect receipt total/order '.$id);
        check((int)$tx->status===($units>=100000000?2:1),'Incorrect payment status '.$id);
        check(DB::table('incoming_transfer_credits')->where('merchant_transaction_id',$id)->where('merchant_id',$tx->merchant_id)->count()===2,'Ownership mismatch');
    }
}
function paced(string $run,int $rate,int $workers,int &$lastOrder,int &$lastEvent,int &$confirmed): void
{
    changeControl(['stop'=>false]);
    $pool=new WorkerPool();
    try {
        $slots=[];
        for ($i=1;$i<=$workers;$i++) {$slots[]=$slot='rate'.$rate.'-'.$i;$pool->start($run,$slot);}
        $pool->waitReady($slots);
        $orders=[];$expected=[];
        for ($i=0;$i<intdiv($rate,2);$i++) {
            $id=++$lastOrder;$network=$id%2?'tron':'ethereum';
            MerchantLoadFixture::order($id,$network);
            $units=match($id%3){0=>30000000,1=>40000000,2=>45000000};
            $orders[]=[$id,$network,60000000];$orders[]=[$id,$network,$units];
            $expected[$id]=60000000+$units;
            if ($expected[$id]>=100000000) ++$confirmed;
        }
        // Exactly rate receipts paced over a 60-second input window.
        $start=clockSeconds();$nextDispatch=$start;$sent=0;$maxBacklog=0;$nextPrint=10;
        $base=$lastEvent;
        while (clockSeconds()-$start<60 || $sent<$rate) {
            $pool->assertRunning();
            $now=clockSeconds();
            $due=min($rate,(int)floor(($now-$start)*$rate/60)+1);
            while ($sent<$due) {
                [$order,$network,$units]=$orders[$sent++];
                MerchantLoadFixture::receipt(++$lastEvent,$order,$network,(string)$units);
            }
            if ($now>=$nextDispatch) {enqueueDue();$nextDispatch=$now+10;}
            $pending=$lastEvent-countDone();$maxBacklog=max($maxBacklog,$pending);
            if ($now-$start>=$nextPrint) {
                printf("PROGRESS rate=%d workers=%d seconds=%d submitted=%d completed=%d backlog=%d\n",$rate,$workers,$nextPrint,$sent,countDone()-$base,$pending);
                $nextPrint+=10;
            }
            usleep(50000);
        }
        $completedAt60=countDone()-$base;
        $drainStart=clockSeconds();$nextDispatch=$drainStart;
        while (countDone()!==$lastEvent || DB::table('jobs')->exists()) {
            check(clockSeconds()-$drainStart<45,'Drain timeout at rate '.$rate);
            $pool->assertRunning();
            if (clockSeconds()>=$nextDispatch) {enqueueDue();$nextDispatch=clockSeconds()+1;}
            usleep(50000);
        }
        $drain=clockSeconds()-$drainStart;
        $pool->finish();
        verifyOrders($expected,$lastEvent,$confirmed);
        $stats=DB::table('cz_load_workers')->whereIn('slot',$slots)->get();
        $activeWorkers=$stats->filter(fn($r)=>(int)$r->processed>0)->count();
        $processed=(int)$stats->sum('processed');
        $latencies=DB::table('incoming_transfer_events as e')
            ->join('incoming_transfer_credits as c','c.incoming_transfer_event_id','=','e.id')
            ->where('e.id','>',$base)->where('e.id','<=',$lastEvent)
            ->selectRaw('TIMESTAMPDIFF(SECOND,e.created_at,c.created_at) AS seconds')->pluck('seconds')
            ->map(fn($v)=>(int)$v)->sort()->values();
        check($latencies->count()===$rate && $latencies->min()>=0,'Invalid receipt latency data');
        $p95=$latencies[(int)ceil($rate*0.95)-1];
        $attemptQuery=DB::table('merchant_processing_tasks')
            ->where('kind','credit_deposit')
            ->whereIn('subject_id',array_map('strval',range($base+1,$lastEvent)));
        check((clone $attemptQuery)->count()===$rate,'Scenario task count mismatch');
        check(!(clone $attemptQuery)->where('attempts','<',1)->exists(),'Unattempted task');
        $attempts=(int)$attemptQuery->sum('attempts');
        check($attempts>=$rate && $processed===$attempts,'Transport attempt count mismatch at rate '.$rate);
        printf("LOAD10B_ATTEMPTS rate=%d attempts=%d retries=%d retry_percent=%.2f pop_transport_retries=%d ack_transport_retries=%d\n",
            $rate,$attempts,$attempts-$rate,100*($attempts-$rate)/$rate,$stats->sum('pop_transport_retries'),$stats->sum('ack_transport_retries'));
        printf("LOAD10B rate=%d workers=%d active_workers=%d receipts=%d completed_at_60s=%d max_backlog=%d drain_seconds=%.3f receipt_p95_seconds=%d lock_retries=%d credits=%d transport=%d backlog=0\n",
            $rate,$workers,$activeWorkers,$rate,$completedAt60,$maxBacklog,$drain,$p95,$stats->sum('lock_retries'),$lastEvent,$processed);
    } finally {$pool->abort();}
}

function crashRecovery(string $run,int &$lastOrder,int &$lastEvent,int &$confirmed): void
{
    $id=++$lastOrder;$event=++$lastEvent;
    MerchantLoadFixture::order($id,'ethereum');
    MerchantLoadFixture::receipt($event,$id,'ethereum','100000000');
    changeControl(['stop'=>false,'crash_ready'=>false]);
    enqueueDue();
    $pool=new WorkerPool();
    try {
        $pool->start($run,'crash',$event);$pool->waitReady(['crash']);
        $end=clockSeconds()+25;
        while (!(bool)control()->crash_ready) {
            $pool->assertRunning();check(clockSeconds()<$end,'Crash barrier timeout');usleep(50000);
        }
        check(DB::table('incoming_transfer_credits')->where('incoming_transfer_event_id',$event)->count()===1,'Expected committed credit before kill');
        $task=DB::table('merchant_processing_tasks')->where('subject_id',(string)$event)->where('kind','credit_deposit')->first();
        check($task && $task->state==='running' && (int)$task->attempts===1,'Expected running task at barrier');
        check(DB::table('jobs')->whereNotNull('reserved_at')->count()===1,'Expected reserved unacknowledged job');
        $pool->stopOne('crash',true);
        // Accelerate the clock deadlines only, AFTER actual process termination.
        DB::table('merchant_processing_tasks')->where('id',$task->id)->update(['lease_until'=>now()->subSecond()]);
        DB::table('jobs')->whereNotNull('reserved_at')->update(['reserved_at'=>time()-181]);
        enqueueDue();
        $fresh=DB::table('merchant_processing_tasks')->where('id',$task->id)->first();
        check($fresh->state==='queued' && $fresh->lease_token!==$task->lease_token,'New lease not issued');
        $pool->start($run,'recover-1');$pool->start($run,'recover-2');
        $pool->waitReady(['recover-1','recover-2']);
        $end=clockSeconds()+25;
        while (countDone()!==$lastEvent || DB::table('jobs')->exists()) {
            $pool->assertRunning();check(clockSeconds()<$end,'Crash recovery timeout');usleep(50000);
        }
        $pool->finish();++$confirmed;
        check((int)DB::table('cz_load_workers')->whereIn('slot',['recover-1','recover-2'])->sum('processed')===2,'Expected stale and replacement job acknowledgements');
        $done=DB::table('merchant_processing_tasks')->where('id',$task->id)->first();
        check($done->state==='done' && (int)$done->attempts===2,'Recovered task attempts mismatch');
        check(DB::table('incoming_transfer_credits')->where('incoming_transfer_event_id',$event)->count()===1,'Duplicate crash credit');
        check(DB::table('merchant_callback_outbox')->where('merchant_transaction_id',$id)->count()===2,'Duplicate crash callbacks');
        verifyOrders([],$lastEvent,$confirmed);
        echo "CRASH_RECOVERY PASS real_process_terminated=1 accelerated_deadlines=1 attempts=2 duplicate_credits=0 duplicate_callbacks=0 backlog=0\n";
    } finally {$pool->abort();}
}

try {
    bootLoad();
    if (($argv[1]??'')==='worker') {
        check(in_array(count($argv),[4,5],true) && preg_match('/^[a-f0-9]{64}$/D',$argv[2])===1,'Invalid worker invocation');
        worker($argv[2],$argv[3],isset($argv[4])?(int)$argv[4]:null);
        exit(0);
    }
    check(($argv[1]??'')==='run' && count($argv)===2,'Usage: php tools/merchant-load/run.php run');
    $run=bin2hex(random_bytes(32));
    initialize($run);
    echo "Dedicated MariaDB benchmark initialized; no live payment flags enabled.\n";
    $lastOrder=0;$lastEvent=0;$confirmed=0;
    foreach ([50=>2,100=>4,200=>8] as $rate=>$workers) paced($run,$rate,$workers,$lastOrder,$lastEvent,$confirmed);
    crashRecovery($run,$lastOrder,$lastEvent,$confirmed);
    check(Http::recorded()->count()===0,'Unexpected HTTP request in parent');
    echo "PASS: 350 paced receipts + 1 worker crash receipt; all credits and outbox totals verified. Test database retained for inspection.\n";
    exit(0);
} catch (Throwable $e) {
    $msg=$e->getMessage();$secret=getenv('CZ_LOAD10B_PASSWORD');
    if (is_string($secret)&&$secret!=='') $msg=str_replace($secret,'[redacted]',$msg);
    fwrite(STDERR,"LOAD10B FAILED ".get_class($e).": ".$msg." (line ".$e->getLine().")\n");
    exit(1);
}
