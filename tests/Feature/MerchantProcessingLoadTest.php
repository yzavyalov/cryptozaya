<?php

namespace Tests\Feature;

use App\Services\Operations\MerchantDepositProcessor;
use App\Services\Operations\MerchantDepositProgress;
use App\Services\Operations\Processing\MerchantProcessingTasks;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Queue;
use App\Jobs\Merchant\RunMerchantProcessingTask;
use Tests\TestCase;

final class MerchantProcessingLoadTest extends TestCase
{
    private ?string $previous = null;
    private MerchantProcessingTasks $tasks;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) $this->fail('pdo_sqlite is required for the load test.');
        $this->previous = DB::getDefaultConnection();
        // Explicitly turn off every boolean switch before selecting the two safe test stages.
        foreach (config('merchant_processing',[]) as $key=>$value) {
            if (is_bool($value)) config(['merchant_processing.'.$key=>false]);
        }
        config([
            'merchant_processing.sweep_planning'=>false,
            'merchant_processing.fee_accrual'=>false,
            'merchant_processing.balance_refresh'=>false,
            'merchant_processing.financial_ledger'=>false,
            'merchant_processing.funding_planning'=>false,
            'merchant_processing.payout_intake'=>false,
            'merchant_processing.payout_execution'=>false,
            'merchant_processing.payout_broadcast'=>false,
            'sandbox_callbacks.enabled'=>false,
            'merchant_callbacks.destinations'=>[],
            'services.tron.grid_key'=>null,
            'services.ethereum.url'=>'https://ethereum.invalid',
            'services.ethereum.secret'=>str_repeat('a',64),
            'services.ethereum.tokens.usdt'=>'0x'.str_repeat('3',40),
            'queue.failed.driver'=>'null',
            'database.connections.merchant_load_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'merchant_processing.enabled' => true,
            'merchant_processing.credit_deposits' => true,
            'merchant_callbacks.enabled' => false,
            'cache.default' => 'array',
        ]);
        DB::purge('merchant_load_test');
        DB::setDefaultConnection('merchant_load_test');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        Http::fake(['*'=>Http::response([],503)]);
        Http::preventStrayRequests();

        foreach (['users', 'merchants'] as $name) {
            Schema::create($name, fn (Blueprint $t) => $t->id());
        }
        Schema::create('wallets', function (Blueprint $t) {
            $t->id(); $t->string('network'); $t->string('number');
        });
        Schema::create('merchant_wallets', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('merchant_id'); $t->string('network'); $t->string('number');
            $t->integer('status'); $t->string('merchant_transaction_id')->nullable(); $t->string('merchant_user_id')->nullable();
        });
        Schema::create('currencies', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('network');
        });
        Schema::create('merchant_transactions', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('merchant_id'); $t->integer('type_transactions'); $t->integer('status');
            $t->string('network'); $t->string('wallet_to'); $t->string('wallet_from')->nullable();
            $t->string('merchant_system_transaction_id'); $t->string('merchant_system_user_id'); $t->string('sum');
            $t->unsignedBigInteger('currency_id'); $t->timestamps();
        });
        Schema::create('merchant_deposit_requests', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('merchant_id'); $t->unsignedBigInteger('merchant_transaction_id')->unique();
            $t->string('request_key'); $t->string('request_hash'); $t->timestamps();
        });
        foreach ([
            '0001_01_01_000002_create_jobs_table.php',
            '2026_12_15_200000_create_outgoing_transfer_attempts_table.php',
            '2026_12_15_220000_add_merchant_source_to_outgoing_transfer_attempts.php',
            '2026_12_15_230000_create_incoming_transfer_events_table.php',
            '2026_12_15_235000_create_incoming_transfer_credits_table.php',
            '2026_12_16_000000_create_merchant_callback_outbox_table.php',
            '2026_12_16_010000_create_crypto_scan_boundaries_table.php',
            '2026_12_26_160000_create_merchant_processing_tasks_table.php',
            '2026_12_26_170000_support_multiple_merchant_deposit_receipts.php',
        ] as $migration) (require database_path('migrations/'.$migration))->up();

        foreach (range(1,10) as $merchant) DB::table('merchants')->insert(['id'=>$merchant]);
        DB::table('currencies')->insert([
            ['id'=>1,'name'=>'USDT (erc20)','network'=>'ethereum'],
            ['id'=>2,'name'=>'USDT (trc20)','network'=>'tron'],
        ]);
        foreach (['ethereum','tron'] as $network)
            DB::table('crypto_scan_boundaries')->insert(['network'=>$network,'first_credit_block'=>100]);
        $this->tasks=app(MerchantProcessingTasks::class);
    }

    protected function tearDown(): void
    {
        if ($this->previous!==null) {
            DB::purge('merchant_load_test');
            DB::setDefaultConnection($this->previous);
        }
        parent::tearDown();
    }

    /** Test-only deterministic address bytes, no key generation or wallet API. */
    private function fixtureAddress(string $network,int $id): string
    {
        $hex=substr(hash('sha256','load-fixture-address-'.$id),0,40);
        if ($network==='ethereum') return '0x'.$hex;
        $body=hex2bin('41'.$hex);
        $bytes=$body.substr(hash('sha256',hash('sha256',$body,true),true),0,4);
        $digits=[0];
        foreach (str_split($bytes) as $byte) {
            $carry=ord($byte);
            foreach ($digits as &$digit) {
                $carry+=$digit*256;
                $digit=$carry%58;
                $carry=intdiv($carry,58);
            }
            unset($digit);
            while ($carry>0) {$digits[]=$carry%58;$carry=intdiv($carry,58);}
        }
        $alphabet='123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        return implode('',array_map(fn($d)=>$alphabet[$d],array_reverse($digits)));
    }

    private function order(int $id,string $network): void
    {
        $merchant=($id-1)%10+1;
        $address=$this->fixtureAddress($network,$id);
        $this->assertSame($address,\App\Services\Operations\RecipientAddress::canonical($network,$address));
        $external='load-order-'.$id;
        DB::table('merchant_wallets')->insert([
            'id'=>$id,'merchant_id'=>$merchant,'network'=>$network,'number'=>$address,
            'status'=>1,'merchant_transaction_id'=>$external,'merchant_user_id'=>(string)$id,
        ]);
        DB::table('merchant_transactions')->insert([
            'id'=>$id,'merchant_id'=>$merchant,'type_transactions'=>1,'status'=>1,'network'=>$network,
            'wallet_to'=>$address,'merchant_system_transaction_id'=>$external,'merchant_system_user_id'=>(string)$id,
            'sum'=>'100','currency_id'=>$network==='ethereum'?1:2,'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('merchant_deposit_requests')->insert([
            'merchant_id'=>$merchant,'merchant_transaction_id'=>$id,'request_key'=>hash('sha256',$external),
            'request_hash'=>hash('sha256','request-'.$external),'created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    private function receipt(int $event,int $order,string $network,string $units,string $state='verified'): void
    {
        DB::table('incoming_transfer_events')->insert([
            'id'=>$event,'network'=>$network,'recipient'=>$this->fixtureAddress($network,$order),
            'sender'=>$this->fixtureAddress($network,999999),
            'tx_hash'=>hash('sha256','load-tx-'.$event),'event_key'=>'log:0','block_hash'=>str_repeat('c',64),
            'block_number'=>101,'asset'=>'USDT','token_address'=>$network==='ethereum'?'0x'.str_repeat('3',40):$this->fixtureAddress('tron',999998),
            'amount_units'=>$units,'decimals'=>6,'payload_hash'=>hash('sha256','load-payload-'.$event),
            'status'=>$state,'created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    /** Consume real database queue payloads through Laravel's Job::fire, not direct processor calls. */
    private function drain(array $queues): array
    {
        $timings=[];
        $connection=Queue::connection('merchant-processing');
        $count=0;
        do {
            $progress=false;
            foreach ($queues as $queue) {
                $job=$connection->pop($queue);
                if (!$job) continue;
                $progress=true;
                $start=hrtime(true);
                $job->fire();
                $timings[]=(hrtime(true)-$start)/1000000;
                $this->assertTrue($job->isDeleted(),'Laravel handler did not acknowledge job');
                $this->assertLessThanOrEqual(2000,++$count,'Runaway queue drain');
            }
        } while ($progress);
        return $timings;
    }

    private function processBurst(int $count): void
    {
        $orders=intdiv($count,2);
        $expected=[];
        for ($i=1;$i<=$orders;$i++) {
            $network=$i%2?'tron':'ethereum';
            $this->order($i,$network);
            $second=match($i%3){0=>30000000,1=>40000000,2=>45000000};
            $this->receipt($i*2-1,$i,$network,'60000000');
            $this->receipt($i*2,$i,$network,(string)$second);
            $expected[$i]=60000000+$second;
        }

        $started=hrtime(true);
        $timings=[];$rounds=0;$discovered=0;$dispatched=0;
        while (DB::table('incoming_transfer_events')->where('status','verified')->exists()) {
            $this->assertLessThan(20,++$rounds,'Load stopped making progress');
            $discovered+=$this->tasks->discover(200);
            $added=$this->tasks->dispatch(300);
            $this->assertGreaterThan(0,$added,'Verified events left without a dispatchable job');
            $dispatched+=$added;
            array_push($timings,...$this->drain(['merchant-credit-tron','merchant-credit-ethereum']));
        }
        $seconds=max((hrtime(true)-$started)/1000000000,0.000001);
        $this->assertSame($count,$discovered);
        $this->assertSame($count,$dispatched);
        $this->assertCount($count,$timings);
        $this->assertSame(0,DB::table('jobs')->count());
        $this->assertSame($count,DB::table('merchant_processing_tasks')->where('state','done')->where('attempts',1)->count());
        $this->assertSame($count,DB::table('incoming_transfer_credits')->count());
        $this->assertSame($count,DB::table('merchant_callback_outbox')->where('event','deposit.received')->count());

        $confirmed=0;
        foreach ($expected as $id=>$units) {
            $tx=DB::table('merchant_transactions')->where('id',$id)->first();
            $progress=MerchantDepositProgress::units($tx,'USDT',null);
            $this->assertSame((string)$units,$progress['received_units']);
            $this->assertSame(2,$progress['receipt_count']);
            $this->assertSame($units<100000000?'partially_paid':($units===100000000?'paid':'overpaid'),$progress['payment_status']);
            $this->assertSame($units<100000000?1:2,(int)$tx->status);
            $this->assertSame(2,DB::table('incoming_transfer_credits')->where('merchant_transaction_id',$id)->where('merchant_id',$tx->merchant_id)->count());
            if ($units>=100000000) ++$confirmed;
        }
        $this->assertSame($confirmed,DB::table('merchant_callback_outbox')->where('event','deposit.confirmed')->count());
        $this->assertSame(0,$this->tasks->discover(200));
        $this->assertSame(0,$this->tasks->dispatch(300));
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
        Http::assertNothingSent();

        sort($timings,SORT_NUMERIC);
        $p95=$timings[(int)ceil(count($timings)*0.95)-1];
        fwrite(STDOUT,sprintf("\nLOAD burst=%d receipts orders=%d merchants=10 rounds=%d elapsed=%.3fs rate=%.1f receipts/min job_p95=%.2fms credits=%d confirmed=%d backlog=0\n",
            $count,$orders,$rounds,$seconds,$count*60/$seconds,$p95,$count,$confirmed));
        // Baseline goal for the isolated preverified credit pipeline, not a production SLA.
        if ($count===50) $this->assertLessThanOrEqual(60.0,$seconds,'Baseline of 50 preverified receipts/min not met');
    }

    public function test_burst_50_verified_receipts(): void {$this->processBurst(50);}
    public function test_burst_100_verified_receipts(): void {$this->processBurst(100);}
    public function test_burst_200_verified_receipts(): void {$this->processBurst(200);}

    public function test_expired_running_claim_after_credit_recovers_without_second_credit(): void
    {
        $this->order(1,'ethereum');
        $this->receipt(1,1,'ethereum','100000000');
        $this->assertSame(1,$this->tasks->discover(200));
        $this->assertSame(1,$this->tasks->dispatch(300));
        $old=DB::table('merchant_processing_tasks')->first();

        // Simulate process death after credit/outbox commit, before task acknowledgement.
        $this->assertSame('credited',app(MerchantDepositProcessor::class)->process(1));
        DB::table('merchant_processing_tasks')->where('id',$old->id)->update([
            'state'=>'running','attempts'=>1,'lease_until'=>now()->subSecond(),
        ]);
        $this->assertSame(1,$this->tasks->dispatch(300));
        $fresh=DB::table('merchant_processing_tasks')->first();
        $this->assertNotSame($old->lease_token,$fresh->lease_token);
        // Old queued transport payload still exists. Recovered job has a fresh lease.
        $this->assertCount(2,$this->drain(['merchant-credit-ethereum']));
        $this->assertSame('done',DB::table('merchant_processing_tasks')->value('state'));
        $this->assertSame(2,(int)DB::table('merchant_processing_tasks')->value('attempts'));
        $this->assertSame(1,DB::table('incoming_transfer_credits')->count());
        $this->assertSame(2,DB::table('merchant_callback_outbox')->count());
        $this->assertSame(0,DB::table('jobs')->count());
        // Replay the completed job at the queue transport level.
        Queue::connection('merchant-processing')->pushOn('merchant-credit-ethereum',
            new RunMerchantProcessingTask((int)$fresh->id,$fresh->lease_token));
        $this->assertCount(1,$this->drain(['merchant-credit-ethereum']));
        $this->assertSame(1,DB::table('incoming_transfer_credits')->count());
        $this->assertSame(2,DB::table('merchant_callback_outbox')->count());
        Http::assertNothingSent();
    }

    public function test_mocked_rpc_outage_keeps_receipts_and_recovers(): void
    {
        $this->order(1,'tron');
        $this->order(2,'ethereum');
        $this->receipt(1,1,'tron','100000000','observed');
        $this->receipt(2,2,'ethereum','100000000','observed');
        $this->assertSame(2,$this->tasks->discover(200));
        $this->assertSame(2,$this->tasks->dispatch(300));
        $this->assertCount(2,$this->drain(['merchant-verify-tron','merchant-verify-ethereum']));
        $this->assertSame(2,DB::table('merchant_processing_tasks')->where('state','retry')->count());
        $this->assertSame(2,DB::table('incoming_transfer_events')->where('status','observed')->count());
        $this->assertSame(0,DB::table('incoming_transfer_credits')->count());
        $this->assertSame(0,DB::table('merchant_callback_outbox')->count());
        $this->assertSame(0,$this->tasks->dispatch(300));
        Http::assertSent(fn($request)=>str_contains($request->url(),'api.trongrid.io/walletsolidity/'));
        Http::assertSent(fn($request)=>str_starts_with($request->url(),'https://ethereum.invalid/tx/'));

        // Model the result of a later successful independent verification, not a real provider response.
        DB::table('incoming_transfer_events')->update(['status'=>'verified']);
        DB::table('merchant_processing_tasks')->update(['next_attempt_at'=>now()->subSecond()]);
        $this->assertSame(2,$this->tasks->discover(200));
        $this->assertSame(4,$this->tasks->dispatch(300));
        $this->assertCount(4,$this->drain(['merchant-verify-tron','merchant-verify-ethereum','merchant-credit-tron','merchant-credit-ethereum']));
        $this->assertSame(4,DB::table('merchant_processing_tasks')->where('state','done')->count());
        $this->assertSame(2,DB::table('incoming_transfer_credits')->count());
        $this->assertSame(4,DB::table('merchant_callback_outbox')->count());
        $this->assertSame(0,DB::table('jobs')->count());
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
        Http::assertSentCount(2);
    }
}
