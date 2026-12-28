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

const LOAD_DB='cryptozayaload10c';
const LOAD_USER='cz_load_10c';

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
    $password=getenv('CZ_LOAD10C_PASSWORD');
    check(is_string($password) && preg_match('/^[a-f0-9]{48}$/D',$password)===1,'Set CZ_LOAD10C_PASSWORD to the dedicated 48-character hex password');
    check(extension_loaded('pdo_mysql'),'pdo_mysql is required');
    $port=getenv('CZ_LOAD10C_PORT')?:'3307';
    check($port==='3307','Invalid local DB port');
    $envFile='.env.cz-load10c-absent-'.bin2hex(random_bytes(16));
    $cache=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cz-load10c-config-'.bin2hex(random_bytes(16)).'.php';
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
    config(['database.connections'=>['load10c'=>$db],'database.default'=>'load10c',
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
    Http::preventStrayRequests();
    DB::purge('load10c');DB::setDefaultConnection('load10c');
    $row=DB::selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account, VERSION() AS version');
    check($row->db===LOAD_DB && str_starts_with($row->account,LOAD_USER.'@'),'Unexpected database/account');
    check(str_contains(strtolower($row->version),'mariadb'),'MariaDB required for this benchmark');
    $server=DB::selectOne('SELECT @@port AS port, @@datadir AS datadir');
    check((int)$server->port===3307 && strtolower(str_replace(chr(92),'/',$server->datadir))==='c:/xampp/mysql-load10b/data/','Wrong isolated MariaDB server');
    // The test account must have database-local grants only, not global privileges or role grants.
    $grants=DB::select('SHOW GRANTS');
    foreach ($grants as $grant) {
        $line=(string)array_values((array)$grant)[0];
        $upper=strtoupper($line);
        check((str_starts_with($upper,'GRANT USAGE ON *.* TO ') || preg_match('/^GRANT (?:ALL PRIVILEGES|ALL) ON `?'.LOAD_DB.'`?\.\* TO /iD',$line))
            && !str_contains($upper,'WITH GRANT OPTION'),'Dedicated account has unexpected grants');
    }
    DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
    require dirname(__DIR__).'/merchant-load/Fixture.php';
    require __DIR__.'/Fakes.php';
    require __DIR__.'/Fixture.php';
    bindFakes();
}

function requestPayout(int $merchant,string $network,int $key,string $amount='10',?int $expectedCode=null): array {
    $data=['address'=>MerchantLoadFixture::fixtureAddress($network,20000+$key),'amount'=>$amount,
        'currency'=>$network==='ethereum'?'USDT (erc20)':'USDT (trc20)','user_id'=>17,'transaction_id'=>'10c-payout-'.$key];
    $res=app(\App\Services\Operations\MerchantWithdrawalService::class)->withdraw(\App\Models\Merchant::findOrFail($merchant),$data);
    $body=$res->getData(true);
    if ($expectedCode!==null) check($res->getStatusCode()===$expectedCode && ($body['code']??null)==='IDEMPOTENCY_CONFLICT','Missing idempotency conflict');
    else check(in_array($res->getStatusCode(),[200,202],true) && isset($body['operation_id']),'Payout intake failed: '.($body['code']??$res->getStatusCode()));
    return $body;
}

function worker(string $run,string $slot,?int $intake): void {
    check(hash_equals(control()->run,$run) && preg_match('/^[a-z0-9-]{1,32}$/D',$slot)===1,'Wrong benchmark run/slot');
    DB::table('cz_load_workers')->insert(['slot'=>$slot,'pid'=>getmypid()]);
    if ($intake!==null) {
        $end=clockSeconds()+30;
        while (!control()->intake_go) {check(clockSeconds()<$end,'Intake barrier timeout');usleep(25000);}
        $r=requestPayout(11,'ethereum',$intake,'60');
        DB::table('cz10c_intakes')->insert(['slot'=>$slot,'operation_id'=>$r['operation_id']]);
        DB::table('cz_load_workers')->where('slot',$slot)->update(['finished'=>true]);
        return;
    }
    $queues=['merchant-credit-tron','merchant-credit-ethereum','merchant-payout-tron','merchant-payout-ethereum','merchant-webhooks'];
    $offset=abs(crc32($slot))%count($queues);
    $queues=array_merge(array_slice($queues,$offset),array_slice($queues,0,$offset));
    $connection=Queue::connection('merchant-processing');
    check($connection instanceof MerchantDatabaseQueue,'Wrong queue driver');
    $deadline=clockSeconds()+300;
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
            $didWork=true;$job->fire();
            check($job->isDeleted(),'Job not acknowledged');
            DB::table('cz_load_workers')->where('slot',$slot)->increment('processed');
        }
        if (!$didWork) {
            if (control()->stop) {
                DB::table('cz_load_workers')->where('slot',$slot)->update(['finished'=>true,
                    'pop_transport_retries'=>$connection->popLockRetryCount(),'ack_transport_retries'=>$connection->ackLockRetryCount()]);
                return;
            }
            usleep(100000);
        }
    }
    throw new RuntimeException('Worker time limit exceeded');
}
final class WorkerPool
{
    private array $processes=[];
    public function start(string $run,string $slot,?int $crashEvent=null): void
    {
        $cmd=[PHP_BINARY,__FILE__,'worker',$run,$slot];
        if ($crashEvent!==null) $cmd[]=(string)$crashEvent;
        $log=tempnam(sys_get_temp_dir(),'cz10c-');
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

function tick(): void {
    // Deliberately shorten test retry delays, never active leases during normal work.
    DB::transaction(function(){
        DB::table('merchant_callback_outbox')->where('status','retry')->whereNull('lease_token')->where('next_attempt_at','>',now())->update(['next_attempt_at'=>now()]);
        DB::table('merchant_processing_tasks')->where('state','retry')->whereIn('kind',['execute_payout','deliver_callback'])
            ->where('next_attempt_at','>',now())->update(['next_attempt_at'=>now()]);
    },5);
    $tasks=app(MerchantProcessingTasks::class);
    $tasks->discover(200);$tasks->dispatch(300);
}
function idle(): bool {
    return !DB::table('jobs')->exists()
        && !DB::table('merchant_processing_tasks')->where('state','<>','done')->exists()
        && !DB::table('merchant_payout_requests')->whereNotIn('state',['confirmed','failed'])->exists()
        && !DB::table('incoming_transfer_events')->where('status','<>','credited')->exists()
        && !DB::table('merchant_callback_outbox')->where('status','<>','delivered')->exists();
}
function drain(WorkerPool $pool): void {
    $end=clockSeconds()+120;
    do {
        $pool->assertRunning();tick();
        check(!DB::table('merchant_processing_tasks')->where('state','review')->exists(),'Task requires review');
        check(!DB::table('merchant_callback_outbox')->where('status','dead')->exists(),'Dead callback');
        if (idle()) return;
        usleep(500000);
    } while(clockSeconds()<$end);
    throw new RuntimeException('Drain timeout; inspect task/request/outbox states');
}
function workers(WorkerPool $pool,string $run,string $prefix,int $n): void {
    changeControl(['stop'=>false]);
    $slots=[];
    foreach(range(1,$n) as $i) {$slots[]=$slot=$prefix.'-'.$i;$pool->start($run,$slot);}
    $pool->waitReady($slots);
}
function audit(int $credits,int $paid,int $failed): void {
    check(DB::table('incoming_transfer_credits')->count()===$credits,'Credit count mismatch');
    check(DB::table('incoming_transfer_events')->where('status','credited')->count()===$credits,'Uncredited receipts');
    check(DB::table('merchant_payout_requests')->where('state','confirmed')->count()===$paid,'Confirmed payout count mismatch');
    check(DB::table('merchant_payout_requests')->where('state','failed')->where('failure_code','INSUFFICIENT_FUNDS')->count()===$failed,'Failed payout count mismatch');
    check(DB::table('merchant_payout_requests')->count()===$paid+$failed,'Payout count mismatch');
    check(DB::table('cz10c_chain_transfers')->count()===$paid && !DB::table('cz10c_chain_transfers')->where('calls','<>',1)->exists(),'Duplicate/missing broadcast');
    check(DB::table('merchant_ledger_outgoing_proofs')->count()===$paid,'Ledger proof count mismatch');
    check(DB::table('merchant_ledger_entries')->count()===2*$paid,'Ledger movement count mismatch');
    check(DB::table('merchant_payout_reservations')->count()===$paid && DB::table('merchant_payout_reservations')->where('state','confirmed')->count()===$paid,'Hold not settled');
    check(!DB::table('outgoing_transfer_attempts')->whereNotNull('active_sender')->exists(),'Sender lock left');
    foreach(DB::table('merchant_payout_requests')->where('state','confirmed')->get() as $r) {
        $tx=DB::table('cz10c_chain_transfers')->where('operation_id',$r->id)->first();
        check($tx && $tx->units===$r->amount_units && $tx->sender===$r->sender && $tx->recipient===$r->recipient,'Wrong simulated transfer');
        $entries=DB::table('merchant_ledger_entries')->where('source_id',$r->id)->get();
        check($entries->count()===2 && $entries->where('direction','debit')->where('asset','USDT')->where('amount_units',$r->amount_units)->count()===1
            && $entries->where('direction','debit')->where('asset',$r->network==='ethereum'?'ETH':'TRX')->where('amount_units','80')->count()===1,'Wrong ledger debit');
    }
    foreach(DB::table("incoming_transfer_credits")->get() as $c) {
        check($c->amount_units==="100000000" && (int)$c->merchant_transaction_id===(int)$c->incoming_transfer_event_id,"Wrong deposit credit");
        $cb=DB::table("merchant_callback_outbox")->where("merchant_transaction_id",$c->merchant_transaction_id);
        check((clone $cb)->where("event","deposit.received")->count()===1 && (clone $cb)->where("event","deposit.confirmed")->count()===1,"Deposit callback duplication/missing");
    }
    foreach(DB::table("merchant_payout_requests")->get() as $r) {
        check(DB::table("merchant_callback_outbox")->where("merchant_transaction_id",$r->merchant_transaction_id)->where("event","withdraw.".$r->state)->count()===1,"Payout callback identity mismatch");
    }
    $expected=2*$credits+$paid+$failed;
    check(DB::table('merchant_callback_outbox')->count()===$expected,'Outbox count mismatch');
    check(DB::table('merchant_callback_outbox')->where('status','delivered')->where('attempts',2)->count()===$expected,'Callback delivery/retry mismatch');
    check(DB::table('cz10c_callback_attempts')->count()===2*$expected,'HTTP attempt count mismatch');
    foreach(DB::table('merchant_callback_outbox')->get() as $r) {
        $calls=DB::table('cz10c_callback_attempts')->where('event_id',$r->id)->orderBy('attempt')->get();
        check($calls->count()===2 && (int)$calls[0]->http_status===503 && (int)$calls[1]->http_status===200
            && $calls[0]->body_hash===hash('sha256',$r->payload) && $calls[1]->body_hash===$calls[0]->body_hash,'Callback retry changed body');
    }
    foreach(DB::table('cz10c_chain_wallets')->get() as $w) {
        $sent='0';$n=0;
        foreach(DB::table('cz10c_chain_transfers')->where('sender',$w->address)->get() as $t) {$sent=bcadd($sent,$t->units,0);$n++;}
        $initial=DB::table('merchant_ledger_openings')->where('address',$w->address)->first();
        $units=json_decode($initial->opening_units,true,512,JSON_THROW_ON_ERROR);
        check(bcsub($units['USDT'],$sent,0)===$w->token_units && bcsub($units[$w->network==='ethereum'?'ETH':'TRX'],(string)(80*$n),0)===$w->native_units,'Balance reconciliation mismatch');
    }
    check(idle(),'Nonempty backlog');
}
function contention(string $run): void {
    $pool=new WorkerPool();
    try {
        $slots=[];
        foreach(range(1,9) as $i) {
            $slots[]=$slot='intake-'.$i;
            $pool->start($run,$slot,$i===9?1:$i);
        }
        $pool->waitReady($slots);changeControl(['intake_go'=>true]);
        foreach($slots as $slot) $pool->stopOne($slot);
        check(DB::table('cz10c_intakes')->count()===9 && DB::table('merchant_payout_requests')->count()===8,'Concurrent intake count mismatch');
        check(DB::table('cz10c_intakes')->where('slot','intake-1')->value('operation_id')===DB::table('cz10c_intakes')->where('slot','intake-9')->value('operation_id'),'Concurrent replay created another payout');
        requestPayout(11,'ethereum',1,'61',409);
        workers($pool,$run,'contention',4);drain($pool);$pool->finish();
        audit(0,1,7);
        echo "CONTENTION PASS requests=8 concurrent_replay=1 conflict=1 confirmed=1 insufficient=7 broadcasts=1\n";
    } finally {$pool->abort();}
}

function paced(string $run,int $rate,int $n,int &$credits,int &$paid): void {
    $pool=new WorkerPool();
    try {
        workers($pool,$run,'rate'.$rate,$n);
        $start=clockSeconds();$nextTick=$start;$nextLog=$start+10;
        $submitted=0;$startCredits=$credits;$startPaid=$paid;
        while ($submitted<$rate || clockSeconds()-$start<60) {
            $pool->assertRunning();
            $now=clockSeconds();$due=min($rate,(int)floor(($now-$start)*$rate/60)+1);
            while($submitted<$due) {
                if ($submitted%2===0) {
                    $id=++$credits;
                    MerchantLoadFixture::receipt($id,$id,$id%2?'ethereum':'tron','100000000');
                } else {
                    $seq=$paid++;
                    $m=($seq-1)%10+1;$network=(intdiv($seq-1,10)%2===0?'ethereum':'tron');
                    $key=1000+$seq;
                    $r=requestPayout($m,$network,$key);
                    // Every request is replayed with the same merchant transaction ID.
                    check(requestPayout($m,$network,$key)['operation_id']===$r['operation_id'],'Paced replay created another payout');
                }
                $submitted++;
            }
            if ($now>=$nextTick) {tick();$nextTick=clockSeconds()+1;}
            if ($now>=$nextLog) {
                $done=DB::table('incoming_transfer_credits')->count()+DB::table('merchant_payout_requests')->where('state','confirmed')->count()-$startCredits-$startPaid;
                printf("PROGRESS rate=%d submitted=%d completed=%d seconds=%.1f\n",$rate,$submitted,$done,$now-$start);
                $nextLog+=10;
            }
            usleep(25000);
        }
        $completed=DB::table('incoming_transfer_credits')->count()+DB::table('merchant_payout_requests')->where('state','confirmed')->count()-$startCredits-$startPaid;
        $drainStart=clockSeconds();drain($pool);$pool->finish();
        audit($credits,$paid,7);
        printf("LOAD10C PASS offered=%d workers=%d deposits=%d payouts=%d complete_at_window_end=%d drain_seconds=%.3f backlog=0\n",
            $rate,$n,$credits-$startCredits,$paid-$startPaid,$completed,clockSeconds()-$drainStart);
    } finally {$pool->abort();}
}
function crashRecovery(string $run,int $credits,int $paid): void {
    $pool=new WorkerPool();
    try {
        $r=requestPayout(12,'tron',9000);$id=$r['operation_id'];
        changeControl(['crash_id'=>$id,'crash_ready'=>false]);
        workers($pool,$run,'crash',1);
        $end=clockSeconds()+60;
        while (!control()->crash_ready) {
            $pool->assertRunning();check(clockSeconds()<$end,'Crash barrier timeout');
            tick();usleep(250000);
        }
        $j=DB::table('outgoing_transfer_attempts')->where('id',$id)->first();
        check($j && $j->status==='payout_unknown' && $j->active_sender!==null,'Missing committed unknown journal');
        check(DB::table('cz10c_chain_transfers')->where('operation_id',$id)->where('calls',1)->count()===1,'Missing simulated accepted transaction');
        $task=DB::table('merchant_processing_tasks')->where('kind','execute_payout')->where('subject_id',$id)->where('state','running')->first();
        check($task!==null,'Missing running crash task');
        $hold=DB::table('merchant_payout_reservations')->where('outgoing_transfer_id',$id)->first();
        check($hold && $hold->state==='attached','Missing active hold');
        $pool->stopOne('crash-1',true);
        changeControl(['crash_id'=>null]);
        // Only this deliberately terminated task and its single reserved transport job.
        check(DB::table('jobs')->count()===1 && DB::table('jobs')->whereNotNull('reserved_at')->count()===1,'Unexpected jobs at crash barrier');
        check(DB::table('merchant_processing_tasks')->where('id',$task->id)->where('state','running')->update(['lease_until'=>now()->subSecond()])===1,'Cannot expire crash task');
        DB::table('jobs')->whereNotNull('reserved_at')->update(['reserved_at'=>time()-181]);
        workers($pool,$run,'recover',2);drain($pool);$pool->finish();
        audit($credits,$paid+1,7);
        check(DB::table('merchant_processing_tasks')->where('id',$task->id)->where('state','done')->value('attempts')>$task->attempts,'No recovery attempt');
        echo "CRASH_RECOVERY PASS real_process_terminated=1 after_simulated_acceptance=1 broadcasts=1 duplicate_debits=0 duplicate_callbacks=0 backlog=0\n";
    } finally {$pool->abort();}
}
try {
    bootLoad();
    if (($argv[1]??'')==='worker') {
        check(in_array(count($argv),[4,5],true) && preg_match('/^[a-f0-9]{64}$/D',$argv[2])===1,'Invalid worker invocation');
        worker($argv[2],$argv[3],isset($argv[4])?(int)$argv[4]:null);exit(0);
    }
    check(($argv[1]??'')==='run' && count($argv)===2,'Usage: php tools/merchant-load10c/run.php run');
    $run=bin2hex(random_bytes(32));
    initialize($run);
    echo "10C isolated MariaDB; fake chain and HTTP; retry deadlines accelerated. No real transfers.\n";
    contention($run);
    $credits=0;$paid=1;
    foreach([50=>2,100=>4,200=>8] as $rate=>$n) paced($run,$rate,$n,$credits,$paid);
    crashRecovery($run,$credits,$paid);
    echo "LOAD10C PASS deposits=175 confirmed_payouts=177 insufficient_payouts=7 callbacks=534 all_settled=1\n";
    exit(0);
} catch(Throwable $e) {
    $msg=$e->getMessage();$secret=getenv('CZ_LOAD10C_PASSWORD');
    if (is_string($secret)&&$secret!=='') $msg=str_replace($secret,'[redacted]',$msg);
    fwrite(STDERR,"LOAD10C FAILED ".get_class($e).": ".$msg." (line ".$e->getLine().")\n");exit(1);
}
