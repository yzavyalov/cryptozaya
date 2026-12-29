<?php

namespace Tests\Feature;

use App\Services\Operations\MerchantDepositProcessor;
use App\Services\Operations\Fees\MerchantFeeLedger;
use App\Services\Operations\Fees\MerchantFeeMath;
use App\Services\Operations\Fees\MerchantFeePlanner;
use App\Services\Operations\Fees\MerchantFeePolicy;
use App\Services\Operations\WalletBalanceSnapshot;
use Illuminate\Support\Str;
use App\Services\Operations\Processing\MerchantProcessingTasks;
use App\Services\Operations\Processing\MerchantProcessingSources;
use App\Services\Operations\Sweep\MerchantSweepPlanner;
use App\Services\Operations\TransferEvidence;
use Illuminate\Support\Facades\Queue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class MerchantFeeLedgerTest extends TestCase
{
    private ?string $previous = null;
    private MerchantDepositProcessor $processor;
    private string $address = '0x1111111111111111111111111111111111111111';
    private string $sender = '0x2222222222222222222222222222222222222222';

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is required.');
        $this->previous = DB::getDefaultConnection();
        config([
            'database.connections.merchant_fee_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'merchant_processing.enabled' => true,
            'merchant_processing.credit_deposits' => true,
            'merchant_processing.sweep_planning' => true,
            'merchant_processing.sweep_execution' => true,
            'merchant_processing.sweep_broadcast' => false,
            'merchant_processing.fee_accrual' => true,
            'merchant_processing.fee_planning' => true,
            'merchant_processing.fee_first_event_id' => '1',
            'merchant_processing.fee_first_credit_id' => '1',
            'merchant_processing.fee_wallets.ethereum' => '0x'.str_repeat('5',40),
            'merchant_processing.fee_batch_min_entries' => 2,
            'merchant_processing.fee_batch_max_wait_minutes' => 15,
            'app.key' => 'base64:'.base64_encode(str_repeat('T',32)),
            'services.ethereum.tokens.usdt' => '0xdac17f958d2ee523a2206206994597c13d831ec7',
            'merchant_processing.sweep_first_credit_id' => '1',
            'merchant_callbacks.enabled' => false,
            'cache.default' => 'array',
        ]);
        DB::purge('merchant_fee_test');
        DB::setDefaultConnection('merchant_fee_test');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        Http::preventStrayRequests();

        Schema::create('users', fn (Blueprint $t) => $t->id());
        Schema::create('merchants', function (Blueprint $t) {
            $t->id(); $t->integer('status');
        });
        Schema::create('wallets', function (Blueprint $t) {
            $t->id(); $t->string('network'); $t->string('number');
        });
        Schema::create('merchant_wallets', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('merchant_id'); $t->string('network'); $t->string('number');
            $t->integer('status'); $t->text('private_key')->nullable(); $t->string('merchant_transaction_id')->nullable(); $t->string('merchant_user_id')->nullable();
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
            '2026_12_27_100000_create_merchant_sweep_plans.php',
            '2026_12_27_110000_create_merchant_sweep_transfers.php',
            '2026_12_27_120000_create_merchant_fee_ledger.php',
            '2026_12_27_130000_create_merchant_fee_transfers.php',
        ] as $migration) (require database_path('migrations/'.$migration))->up();

        DB::table('merchants')->insert([['id' => 1, 'status' => 2], ['id' => 2, 'status' => 2]]);
        DB::table('currencies')->insert(['id' => 1, 'name' => 'USDT (erc20)', 'network' => 'ethereum']);
        DB::table('merchant_wallets')->insert([
            'id' => 1, 'merchant_id' => 1, 'network' => 'ethereum', 'number' => $this->address,
            'status' => 1, 'merchant_transaction_id' => 'order-1', 'merchant_user_id' => '17',
        ]);
        DB::table('merchant_wallets')->insert([
            'id' => 2, 'merchant_id' => 1, 'network' => 'ethereum', 'number' => '0x'.str_repeat('4',40),
            'status' => 3,
        ]);
        DB::table('merchant_transactions')->insert([
            'id' => 1, 'merchant_id' => 1, 'type_transactions' => 1, 'status' => 1, 'network' => 'ethereum',
            'wallet_to' => $this->address, 'merchant_system_transaction_id' => 'order-1', 'merchant_system_user_id' => '17',
            'sum' => '100', 'currency_id' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('merchant_deposit_requests')->insert([
            'merchant_id' => 1, 'merchant_transaction_id' => 1, 'request_key' => str_repeat('a',64),
            'request_hash' => str_repeat('b',64), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('crypto_scan_boundaries')->insert(['network' => 'ethereum', 'first_credit_block' => 100]);
        DB::table('merchant_wallets')->update(['private_key'=>'fake-encrypted-wallet']);
        $this->processor = app(MerchantDepositProcessor::class);
    }

    protected function tearDown(): void
    {
        if ($this->previous !== null) {
            DB::purge('merchant_fee_test');
            DB::setDefaultConnection($this->previous);
        }
        parent::tearDown();
    }

    private function event(int $id, string $units, array $changes = []): void
    {
        DB::table('incoming_transfer_events')->insert(array_replace([
            'id' => $id, 'network' => 'ethereum', 'recipient' => $this->address, 'sender' => $this->sender,
            'tx_hash' => hash('sha256', 'tx-'.$id), 'event_key' => 'log:0', 'block_hash' => str_repeat('c',64),
            'block_number' => 101, 'asset' => 'USDT', 'token_address' => '0xdac17f958d2ee523a2206206994597c13d831ec7',
            'amount_units' => $units, 'decimals' => 6, 'payload_hash' => hash('sha256','payload-'.$id),
            'status' => 'verified', 'created_at' => now(), 'updated_at' => now(),
        ], $changes));
    }

    private function receipt(int $id, string $units, array $changes = []): int
    {
        $this->event($id, $units, $changes);
        $this->assertSame('credited', $this->processor->process($id));
        return (int) DB::table('incoming_transfer_credits')->where('incoming_transfer_event_id', $id)->value('id');
    }

    private function ledger(): MerchantFeeLedger { return app(MerchantFeeLedger::class); }
    private function feePlanner(): MerchantFeePlanner { return app(MerchantFeePlanner::class); }

    private function mainEvent(int $id,string $units,array $changes=[]): void
    {
        $this->event($id,$units,array_replace(['recipient'=>'0x'.str_repeat('4',40)],$changes));
    }

    private function entry(string $type,string $id): object
    {
        return DB::table('merchant_fee_entries')->where('source_type',$type)->where('source_id',$id)->first();
    }

    /** Construct finalized rows using 03A planner and exact 03B journal fingerprint. No blockchain calls. */
    private function collection(int $eventId,string $units): object
    {
        $credit=$this->receipt($eventId,$units);
        $this->assertSame('done',app(MerchantSweepPlanner::class)->plan($credit));
        $batch=DB::table('merchant_sweep_batches')->where('active_wallet_id',1)->first();
        $hash='0x'.hash('sha256','sweep-'.$eventId);
        $id=(string)Str::uuid();
        $amount=WalletBalanceSnapshot::decimal($batch->principal_units,6);
        $intent=['network'=>'ethereum','asset'=>'USDT','sender'=>$batch->source_address,'recipient'=>$batch->main_address,
            'amount'=>$amount,'maxFeeUnits'=>'100'];
        DB::table('outgoing_transfer_attempts')->insert([
            'id'=>$id,'user_id'=>null,'source'=>'merchant_sweep','merchant_id'=>1,'merchant_transaction_id'=>null,
            'wallet_type'=>'merchant_wallet','wallet_id'=>1,'network'=>'ethereum','sender'=>$batch->source_address,
            'recipient'=>$batch->main_address,'asset'=>'USDT','amount'=>$amount,
            'request_hash'=>hash('sha256',json_encode([$batch->id,'sweep',$intent],JSON_THROW_ON_ERROR)),
            'status'=>'confirmed','tx_hash'=>$hash,'active_sender'=>null,'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('merchant_sweep_transfers')->insert([
            'id'=>$id,'sweep_batch_id'=>$batch->id,'purpose'=>'sweep','amount_units'=>$batch->principal_units,
            'max_fee_units'=>'100','broadcast_claimed_at'=>now(),'finalized_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('merchant_sweep_batches')->where('id',$batch->id)->update(['state'=>'collected','active_wallet_id'=>null,'last_result'=>'sweep_finalized']);
        $batch->hash=$hash;
        $batch->operation=$id;
        return $batch;
    }

    public function test_exact_math_and_sweep_fractional_carry(): void
    {
        $this->assertSame(['fee_units'=>'500000','remainder'=>0],MerchantFeeMath::calculate('100000000'));
        $this->assertSame(['fee_units'=>'0','remainder'=>199],MerchantFeeMath::calculate('199'));
        $this->assertSame(['fee_units'=>'1','remainder'=>0],MerchantFeeMath::calculate('1',199));
        $large='1'.str_repeat('0',77);
        $this->assertSame(['fee_units'=>'5'.str_repeat('0',74),'remainder'=>0],MerchantFeeMath::calculate($large));
        $a=$this->collection(1,'199');
        $b=$this->collection(2,'1');
        $this->assertSame('done',$this->ledger()->accrueSweep($a->id));
        $this->assertSame('done',$this->ledger()->accrueSweep($a->id));
        $this->assertSame('done',$this->ledger()->accrueSweep($b->id));
        $this->assertSame('0',$this->entry('sweep_batch',$a->id)->fee_units);
        $this->assertSame('1',$this->entry('sweep_batch',$b->id)->fee_units);
        $this->assertSame(0,(int)DB::table('merchant_fee_accounts')->value('sweep_remainder'));
        $this->assertSame(2,DB::table('merchant_fee_entries')->count());
    }

    public function test_external_topups_are_each_charged_and_reserved_separately(): void
    {
        $this->mainEvent(1,'100000000');
        $this->mainEvent(2,'200000000');
        $this->assertSame('done',$this->ledger()->accrueMain(1));
        $this->assertSame('done',$this->ledger()->accrueMain(1));
        $this->assertSame('done',$this->ledger()->accrueMain(2));
        $a=$this->entry('main_event','1'); $b=$this->entry('main_event','2');
        $this->assertSame('external',$a->classification);
        $this->assertSame('500000',$a->fee_units);
        $this->assertSame('1000000',$b->fee_units);
        $this->assertSame('done',$this->feePlanner()->plan($a->id));
        $this->assertSame('done',$this->feePlanner()->plan($a->id));
        $this->assertSame('done',$this->feePlanner()->plan($b->id));
        $this->assertSame(2,DB::table('merchant_fee_batches')->count());
        $this->assertSame(2,DB::table('merchant_fee_entries')->where('state','reserved')->count());
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
        Http::assertNothingSent();
    }

    public function test_sweeps_are_grouped_without_charging_scanner_echo_twice(): void
    {
        $a=$this->collection(1,'100000000');
        $b=$this->collection(2,'250000000');
        $this->mainEvent(3,'100000000',['sender'=>$this->address,'tx_hash'=>substr($a->hash,2)]);
        $this->assertSame('done',$this->ledger()->accrueMain(3));
        $this->assertSame('sweep_echo',$this->entry('main_event','3')->classification);
        $this->assertSame('0',$this->entry('main_event','3')->fee_units);
        $this->assertSame('done',$this->ledger()->accrueSweep($a->id));
        $first=$this->entry('sweep_batch',$a->id);
        $this->assertSame('retry',$this->feePlanner()->plan($first->id));
        $this->assertSame('done',$this->ledger()->accrueSweep($b->id));
        $second=$this->entry('sweep_batch',$b->id);
        $this->assertSame('done',$this->feePlanner()->plan($first->id));
        $this->assertSame('done',$this->feePlanner()->plan($second->id));
        $batch=DB::table('merchant_fee_batches')->first();
        $this->assertSame('1750000',$batch->fee_units);
        $this->assertSame('sweep',$batch->kind);
        $this->assertSame(2,(int)$batch->entry_count);
        $this->assertSame(1,DB::table('merchant_fee_batches')->count());
        $this->assertSame(2,DB::table('outgoing_transfer_attempts')->count());
    }

    public function test_internal_payout_return_and_unattributed_deposit_are_not_external(): void
    {
        $payout='0x'.str_repeat('6',40);
        DB::table('merchant_wallets')->insert(['id'=>3,'merchant_id'=>1,'network'=>'ethereum','number'=>$payout,'status'=>2]);
        $this->mainEvent(1,'100000000',['sender'=>$payout]);
        $this->mainEvent(2,'100000000',['sender'=>$this->address]);
        $this->assertSame('done',$this->ledger()->accrueMain(1));
        $this->assertSame('internal',$this->entry('main_event','1')->classification);
        $this->assertSame('review',$this->ledger()->accrueMain(2));
        $this->assertSame('unattributed_deposit_sender',$this->entry('main_event','2')->reason);
        $this->assertSame(0,DB::table('merchant_fee_entries')->where('state','pending')->count());
    }

    public function test_pending_sweep_echo_retries_until_finalized(): void
    {
        $a=$this->collection(1,'100000000');
        DB::table('merchant_sweep_batches')->where('id',$a->id)->update(['state'=>'sweeping','active_wallet_id'=>1]);
        DB::table('outgoing_transfer_attempts')->where('id',$a->operation)->update(['status'=>'sweep_unknown','active_sender'=>hash('sha256','ethereum:'.$this->address)]);
        DB::table('merchant_sweep_transfers')->where('id',$a->operation)->update(['finalized_at'=>null]);
        $this->mainEvent(2,'100000000',['sender'=>$this->address,'tx_hash'=>substr($a->hash,2)]);
        $this->assertSame('retry',$this->ledger()->accrueMain(2));
        $this->assertSame('retry',$this->ledger()->accrueSweep($a->id));
        $this->assertSame(0,DB::table('merchant_fee_entries')->count());
    }

    public function test_verified_identity_and_explicit_boundaries_required(): void
    {
        $this->mainEvent(1,'100000000',['status'=>'observed']);
        $this->mainEvent(2,'100000000',['block_number'=>99]);
        $this->mainEvent(3,'100000000',['token_address'=>'0x'.str_repeat('9',40)]);
        $this->assertSame('retry',$this->ledger()->accrueMain(1));
        $this->assertSame('review',$this->ledger()->accrueMain(2));
        $this->assertSame('review',$this->ledger()->accrueMain(3));
        config(['merchant_processing.fee_first_event_id'=>null]);
        $this->assertFalse(MerchantFeePolicy::enabled());
        $this->assertSame('retry',$this->ledger()->accrueMain(2));
        $this->assertSame(0,DB::table('merchant_fee_entries')->count());
    }

    public function test_corrupt_sweep_amount_is_not_charged(): void
    {
        $a=$this->collection(1,'100000000');
        DB::table('merchant_sweep_transfers')->where('id',$a->operation)->update(['amount_units'=>'99999999']);
        $this->assertSame('review',$this->ledger()->accrueSweep($a->id));
        $this->assertSame(0,DB::table('merchant_fee_entries')->count());
    }

    public function test_cross_merchant_and_service_wallet_collision_fail_closed(): void
    {
        $other='0x'.str_repeat('7',40);
        DB::table('merchant_wallets')->insert(['id'=>3,'merchant_id'=>2,'network'=>'ethereum','number'=>$other,'status'=>3]);
        $this->mainEvent(1,'100000000',['sender'=>$other]);
        $this->assertSame('review',$this->ledger()->accrueMain(1));
        $this->mainEvent(2,'100000000');
        $this->assertSame('done',$this->ledger()->accrueMain(2));
        config(['merchant_processing.fee_wallets.ethereum'=>$other]);
        $this->assertSame('review',$this->feePlanner()->plan($this->entry('main_event','2')->id));
        $this->assertSame(0,DB::table('merchant_fee_batches')->count());
    }

    public function test_sweep_small_batch_is_planned_after_configured_wait(): void
    {
        $a=$this->collection(1,'100000000');
        $this->assertSame('done',$this->ledger()->accrueSweep($a->id));
        $entry=$this->entry('sweep_batch',$a->id);
        $this->assertSame('retry',$this->feePlanner()->plan($entry->id));
        DB::table('merchant_fee_entries')->where('id',$entry->id)->update(['created_at'=>now()->subMinutes(16)]);
        $this->assertSame('done',$this->feePlanner()->plan($entry->id));
        $this->assertSame('500000',DB::table('merchant_fee_batches')->value('fee_units'));
    }

    public function test_tron_direct_usdt_fee_is_exact_and_network_scoped(): void
    {
        $main='TD5gsCwxykWsLN9aPrq2TAfNjByuZKYp4E';
        DB::table('merchant_wallets')->where('id',2)->update(['network'=>'tron','number'=>$main]);
        DB::table('crypto_scan_boundaries')->insert(['network'=>'tron','first_credit_block'=>100]);
        config(['merchant_processing.fee_wallets.tron'=>'TLjCNWCDT5eP5de14tco1WgHs66BNqDLVQ']);
        $this->mainEvent(1,'123456789',[
            'network'=>'tron','recipient'=>$main,'sender'=>'TBXSw8fM4jpQkGc6zZjsVABFpVN7UvXPdV',
            'token_address'=>'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
        ]);
        $this->assertSame('done',$this->ledger()->accrueMain(1));
        $e=$this->entry('main_event','1');
        $this->assertSame('617283',$e->fee_units);
        $this->assertSame('done',$this->feePlanner()->plan($e->id));
        $this->assertSame('tron',DB::table('merchant_fee_batches')->value('network'));
        $this->assertSame('USDT',DB::table('merchant_fee_batches')->value('asset'));
    }

    public function test_fee_queue_discovery_is_opt_in_and_durable(): void
    {
        $this->mainEvent(1,'100000000');
        $tasks=app(MerchantProcessingTasks::class);
        config(['merchant_processing.fee_accrual'=>false]);
        $this->assertSame(0,$tasks->discover(100));
        config(['merchant_processing.fee_accrual'=>true]);
        $this->assertSame(1,$tasks->discover(100));
        $this->assertSame(0,$tasks->discover(100));
        Queue::fake();
        $this->assertSame(1,$tasks->dispatch(300));
        $t=DB::table('merchant_processing_tasks')->first();
        $this->assertSame('merchant-fee-main-ethereum',$t->queue);
        $tasks->run((int)$t->id,$t->lease_token);
        $this->assertSame('done',DB::table('merchant_processing_tasks')->where('id',$t->id)->value('state'));
        $this->assertSame(1,$tasks->discover(100));
        $this->assertSame(1,DB::table('merchant_processing_tasks')->where('kind',MerchantProcessingSources::FEE_PLAN)->count());
        Http::assertNothingSent();
    }

    private function plannedFee(): string
    {
        $this->mainEvent(1,'100000000');
        $this->assertSame('done',$this->ledger()->accrueMain(1));
        $this->assertSame('done',$this->feePlanner()->plan((int)$this->entry('main_event','1')->id));
        return $this->entry('main_event','1')->fee_batch_id;
    }

    private function feeExecutorMocks(string $assetBalance='100000000',string $nativeBalance='1000000'): array
    {
        $quote=\Mockery::mock(\App\Services\Operations\Sweep\MerchantSweepQuoteProvider::class);
        $quote->shouldReceive('quote')->andReturnUsing(fn($network,$asset,$from,$to,$amount)=>
            \App\Services\Operations\OutgoingPreflight::describe($network,$asset,TransferEvidence::units($amount,6),$assetBalance,$nativeBalance,'100'));
        $this->app->instance(\App\Services\Operations\Sweep\MerchantSweepQuoteProvider::class,$quote);
        $gateway=\Mockery::mock(\App\Services\Operations\Sweep\MerchantSweepGateway::class);
        $proof=\Mockery::mock(\App\Services\Operations\OutgoingReconciliationService::class);
        $this->app->instance(\App\Services\Operations\Sweep\MerchantSweepGateway::class,$gateway);
        $this->app->instance(\App\Services\Operations\OutgoingReconciliationService::class,$proof);
        return [$gateway,$proof,app(\App\Services\Operations\Fees\MerchantFeeExecutor::class)];
    }

    public function test_fee_execution_opt_in_and_lost_reply_is_never_rebroadcast(): void
    {
        $id=$this->plannedFee();
        [$gateway,$proof,$executor]=$this->feeExecutorMocks();
        $hash='0x'.str_repeat('a',64);
        $unsigned='0x0102'; $signature='0x'.str_repeat('b',130);
        $gateway->shouldReceive('sign')->once()->andReturn(compact('unsigned','signature','hash'));
        $gateway->shouldReceive('verify')->once()->andReturn(['verified'=>true,'hash'=>$hash]);
        $gateway->shouldReceive('broadcastFee')->once()->andReturnUsing(function () use ($hash) {
            $row=DB::table('outgoing_transfer_attempts')->where('source','merchant_fee')->first();
            $transfer=DB::table('merchant_fee_transfers')->where('id',$row->id)->first();
            $this->assertSame(0,DB::transactionLevel());
            $this->assertSame('fee_unknown',$row->status);
            $this->assertSame($hash,$row->tx_hash);
            $this->assertNotNull($transfer->broadcast_claimed_at);
            $this->assertStringNotContainsString('unsigned',$transfer->signed_payload);
            throw new \RuntimeException('simulated lost reply');
        });
        $proof->shouldReceive('finalizedEvidence')->twice()->withArgs(fn($row)=>$row->tx_hash===$hash && $row->amount==='0.5')
            ->andReturn(null,'confirmed');
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame(0,DB::table('merchant_fee_transfers')->count());
        config(['merchant_processing.fee_execution'=>true,'merchant_processing.fee_broadcast'=>false]);
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame('fee_signed',DB::table('outgoing_transfer_attempts')->where('source','merchant_fee')->value('status'));
        $this->assertSame('retry',$executor->process($id));
        config(['merchant_processing.fee_broadcast'=>true]);
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame('reserved',$this->entry('main_event','1')->state);
        $this->assertSame('done',$executor->process($id));
        $this->assertSame('done',$executor->process($id));
        $this->assertSame('paid',$this->entry('main_event','1')->state);
        $this->assertNull(DB::table('outgoing_transfer_attempts')->where('source','merchant_fee')->value('active_sender'));
        $this->assertNull(DB::table('merchant_fee_transfers')->value('signed_payload'));
    }

    public function test_fee_reserve_blocks_underfunded_settlement_and_survives_disabled_accounting(): void
    {
        $id=$this->plannedFee();
        $this->mainEvent(2,'200000000');
        $this->assertSame('done',$this->ledger()->accrueMain(2));
        config(['merchant_processing.fee_execution'=>true]);
        [$gateway,$proof,$executor]=$this->feeExecutorMocks('1000000');
        try { $executor->process($id); $this->fail('Underfunded settlement must be rejected.'); }
        catch (\RuntimeException $e) { $this->assertSame('Merchant fee reserve insufficient.',$e->getMessage()); }
        $this->assertSame(0,DB::table('merchant_fee_transfers')->count());
        config(['merchant_processing.fee_accrual'=>false]);
        $wallet=DB::table('merchant_wallets')->where('id',2)->first();
        $this->assertTrue(\App\Services\Operations\Fees\MerchantFeeLiabilities::applies($wallet));
        $q=\App\Services\Operations\OutgoingPreflight::describe('ethereum','USDT','1000000','2000000','1000000','100');
        $this->expectException(\RuntimeException::class);
        DB::transaction(fn()=>\App\Services\Operations\Fees\MerchantFeeLiabilities::assertFunds($wallet,'USDT',$q));
    }

    public function test_fee_execution_rejects_modified_source(): void
    {
        $id=$this->plannedFee();
        config(['merchant_processing.fee_execution'=>true]);
        [$gateway,$proof,$executor]=$this->feeExecutorMocks();
        DB::table('incoming_transfer_events')->where('id',1)->update(['amount_units'=>'200000000']);
        $this->assertSame('review',$executor->process($id));
        $this->assertSame('reserved',$this->entry('main_event','1')->state);
        $this->assertSame(0,DB::table('merchant_fee_transfers')->count());
    }

    public function test_sweep_fee_revalidation_checks_original_decimals_and_boundaries(): void
    {
        $batch=$this->collection(1,'100000000');
        $this->assertSame('done',$this->ledger()->accrueSweep($batch->id));
        $entry=$this->entry('sweep_batch',$batch->id);
        $account=DB::table('merchant_fee_accounts')->where('id',$entry->fee_account_id)->first();
        $matches=fn()=>DB::transaction(fn()=>$this->ledger()->sourceMatches($account,$entry));
        $this->assertTrue($matches());
        DB::table('incoming_transfer_events')->where('id',1)->update(['decimals'=>18]);
        $this->assertFalse($matches());
        DB::table('incoming_transfer_events')->where('id',1)->update(['decimals'=>6]);
        DB::table('incoming_transfer_credits')->where('incoming_transfer_event_id',1)->update(['decimals'=>18]);
        $this->assertFalse($matches());
        DB::table('incoming_transfer_credits')->where('incoming_transfer_event_id',1)->update(['decimals'=>6]);
        DB::table('crypto_scan_boundaries')->where('network','ethereum')->update(['first_credit_block'=>102]);
        $this->assertFalse($matches());
        DB::table('crypto_scan_boundaries')->where('network','ethereum')->update(['first_credit_block'=>100]);
        config(['merchant_processing.fee_first_credit_id'=>'2']);
        $this->assertFalse($matches());
        config(['merchant_processing.fee_first_credit_id'=>'1']);
        $this->assertTrue($matches());

        // The executor must refuse this source without signing or creating an outgoing journal.
        config(['merchant_processing.fee_batch_min_entries'=>1,'merchant_processing.fee_execution'=>true]);
        $this->assertSame('done',$this->feePlanner()->plan((int)$entry->id));
        $id=$this->entry('sweep_batch',$batch->id)->fee_batch_id;
        [$gateway,$proof,$executor]=$this->feeExecutorMocks();
        DB::table('incoming_transfer_events')->where('id',1)->update(['decimals'=>18]);
        $this->assertSame('review',$executor->process($id));
        $this->assertSame('reserved',$this->entry('sweep_batch',$batch->id)->state);
        $this->assertSame(0,DB::table('merchant_fee_transfers')->count());
    }

    public function test_external_fee_revalidation_refuses_event_below_configured_floor(): void
    {
        $id=$this->plannedFee();
        config(['merchant_processing.fee_execution'=>true,'merchant_processing.fee_first_event_id'=>'2']);
        [$gateway,$proof,$executor]=$this->feeExecutorMocks();
        $this->assertSame('review',$executor->process($id));
        $this->assertSame('reserved',$this->entry('main_event','1')->state);
        $this->assertSame(0,DB::table('merchant_fee_transfers')->count());
    }

    public function test_fee_execution_queue_discovery_is_idempotent(): void
    {
        $id=$this->plannedFee();
        $tasks=app(MerchantProcessingTasks::class);
        $tasks->discover(100);
        $this->assertSame(0,DB::table('merchant_processing_tasks')->where('kind','fee_execute')->count());
        config(['merchant_processing.fee_execution'=>true]);
        $tasks->discover(100); $tasks->discover(100);
        $this->assertSame(1,DB::table('merchant_processing_tasks')->where('kind','fee_execute')->where('subject_id',$id)->count());
    }

    public function test_grouped_fee_uses_one_transfer_and_finalized_failure_keeps_reservations(): void
    {
        $a=$this->collection(1,'100000000');
        $b=$this->collection(2,'200000000');
        $this->assertSame('done',$this->ledger()->accrueSweep($a->id));
        $this->assertSame('done',$this->ledger()->accrueSweep($b->id));
        $entry=$this->entry('sweep_batch',$a->id);
        $this->assertSame('done',$this->feePlanner()->plan((int)$entry->id));
        $id=$this->entry('sweep_batch',$a->id)->fee_batch_id;
        $this->assertSame($id,$this->entry('sweep_batch',$b->id)->fee_batch_id);
        config(['merchant_processing.fee_execution'=>true,'merchant_processing.fee_broadcast'=>true]);
        [$gateway,$proof,$executor]=$this->feeExecutorMocks();
        $hash='0x'.str_repeat('f',64); $unsigned='0x0102'; $signature='0x'.str_repeat('b',130);
        $gateway->shouldReceive('sign')->once()->withArgs(fn($intent,$key)=>$intent['amount']==='1.5')->andReturn(compact('unsigned','signature','hash'));
        $gateway->shouldReceive('verify')->once()->andReturn(['verified'=>true,'hash'=>$hash]);
        $gateway->shouldReceive('broadcastFee')->once()->andReturn(['status'=>'submitted','hash'=>$hash]);
        $proof->shouldReceive('finalizedEvidence')->once()->andReturn('failed');
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame('review',$executor->process($id));
        $this->assertSame(1,DB::table('merchant_fee_transfers')->count());
        $this->assertSame(2,DB::table('merchant_fee_entries')->where('fee_batch_id',$id)->where('state','reserved')->count());
        $this->assertSame('review',DB::table('merchant_fee_batches')->where('id',$id)->value('state'));
        $this->assertNull(DB::table('outgoing_transfer_attempts')->where('source','merchant_fee')->value('active_sender'));
    }
}
