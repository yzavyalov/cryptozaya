<?php

namespace Tests\Feature;

use App\Services\Operations\MerchantDepositProcessor;
use App\Services\Operations\Funding\MerchantFundingRequests;
use App\Services\Operations\Funding\MerchantFundingExecutor;
use App\Services\Operations\Ledger\MerchantFinalizedBalanceProvider;
use App\Services\Operations\Sweep\MerchantSweepGateway;
use App\Services\Operations\OutgoingReconciliationService;
use App\Services\Operations\Balances\MerchantBalancePolicy;
use App\Services\Operations\Balances\MerchantBalanceProvider;
use App\Services\Operations\Balances\MerchantBalanceRefresh;
use App\Services\Operations\Balances\MerchantBalanceReport;
use App\Services\Operations\Balances\MerchantPayoutReservations;
use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\Sweep\MerchantSweepQuoteProvider;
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

final class MerchantPayoutFundingTest extends TestCase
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
            'database.connections.merchant_funding_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'merchant_processing.enabled' => true,
            'merchant_processing.financial_ledger' => true,
            'merchant_processing.funding_planning' => true,
            'merchant_processing.funding_execution' => false,
            'merchant_processing.funding_broadcast' => false,
            'merchant_processing.balance_refresh' => false,
            'merchant_processing.payout_reservations' => false,
            'merchant_processing.balance_snapshot_seconds' => 120,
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
        DB::purge('merchant_funding_test');
        DB::setDefaultConnection('merchant_funding_test');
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
            '2026_12_27_140000_create_merchant_balance_accounting.php',
            '2026_12_27_150000_create_merchant_financial_ledger.php',
            '2026_12_27_160000_create_merchant_payout_funding.php',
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
        DB::table('merchant_wallets')->insert([
            'id'=>3,'merchant_id'=>1,'network'=>'ethereum','number'=>'0x'.str_repeat('6',40),'status'=>2,
            'private_key'=>'fake-encrypted-wallet',
        ]);
        DB::table('merchant_wallets')->insert([
            'id'=>4,'merchant_id'=>2,'network'=>'ethereum','number'=>'0x'.str_repeat('7',40),'status'=>2,
            'private_key'=>'fake-encrypted-wallet',
        ]);
        $this->processor = app(MerchantDepositProcessor::class);
    }

    protected function tearDown(): void
    {
        if ($this->previous !== null) {
            DB::purge('merchant_funding_test');
            DB::setDefaultConnection($this->previous);
        }
        parent::tearDown();
    }


    private function service(): MerchantFundingRequests { return app(MerchantFundingRequests::class); }

    private function manual(string $key='manual-1',string $amount='10'): object
    {
        return $this->service()->manual(1,'ethereum','USDT',$amount,$key);
    }

    private function reject(callable $fn,string $message): void
    {
        try { $fn(); $this->fail('Expected operation to be refused.'); }
        catch (\RuntimeException $e) { $this->assertSame($message,$e->getMessage()); }
    }

    private function mocks(string $token='100000000',string $native='1000'): array
    {
        $q=\Mockery::mock(MerchantSweepQuoteProvider::class);
        $q->shouldReceive('quote')->andReturnUsing(fn($network,$asset,$from,$to,$amount)=>OutgoingPreflight::describe(
            $network,$asset,TransferEvidence::units($amount,$asset==='ETH'?18:6),$asset==='ETH'?$native:$token,$native,'100'));
        $this->app->instance(MerchantSweepQuoteProvider::class,$q);
        $g=\Mockery::mock(MerchantSweepGateway::class);
        $e=\Mockery::mock(OutgoingReconciliationService::class);
        $this->app->instance(MerchantSweepGateway::class,$g);
        $this->app->instance(OutgoingReconciliationService::class,$e);
        return [$g,$e,app(MerchantFundingExecutor::class)];
    }

    private function balance(string $units,int $block=200): void
    {
        $p=\Mockery::mock(MerchantFinalizedBalanceProvider::class);
        $p->shouldReceive('read')->once()->with('ethereum','0x'.str_repeat('6',40))->andReturn([
            'network'=>'ethereum','address'=>'0x'.str_repeat('6',40),'method'=>'ethereum_finalized_hash',
            'block_number'=>$block,'block_hash'=>str_repeat('a',64),'balances'=>['ETH'=>'1000','USDT'=>$units,'USDC'=>'0']]);
        $this->app->instance(MerchantFinalizedBalanceProvider::class,$p);
    }

    private function requestState(string $id): object
    {
        return DB::table('merchant_funding_requests')->where('id',$id)->first();
    }

    public function test_manual_is_scoped_exact_idempotent_and_cancellable_before_claim(): void
    {
        $r=$this->manual(); $this->assertSame('10000000',$r->amount_units);
        $this->assertEquals(2,$r->main_wallet_id); $this->assertEquals(3,$r->payout_wallet_id);
        $this->assertSame($r->id,$this->manual('manual-1','10.00')->id);
        $this->reject(fn()=>$this->manual('manual-1','11'),'Funding request conflict.');
        $this->reject(fn()=>$this->manual('new'),'Funding already pending.');
        $this->assertFalse($this->service()->cancel(2,$r->id));
        $this->assertTrue($this->service()->cancel(1,$r->id));
        $this->assertSame('cancelled',$this->requestState($r->id)->state);
        $this->assertNotSame($r->id,$this->manual('new')->id);
    }

    public function test_missing_duplicate_or_cross_merchant_wallets_are_refused(): void
    {
        $this->reject(fn()=>$this->service()->manual(2,'ethereum','USDT','10','x'),'Exactly one main and one payout wallet required.');
        DB::table('merchant_wallets')->where('id',4)->update(['merchant_id'=>1]);
        $this->reject(fn()=>$this->manual(),'Exactly one main and one payout wallet required.');
        $this->assertSame(0,DB::table('merchant_funding_requests')->count());
    }

    public function test_disabled_and_manual_queue_discovery_is_idempotent(): void
    {
        config(['merchant_processing.funding_planning'=>false]);
        $this->reject(fn()=>$this->manual(),'Funding planning disabled or invalid context.');
        config(['merchant_processing.funding_planning'=>true]);
        $r=$this->manual();
        $tasks=app(MerchantProcessingTasks::class);
        $tasks->discover(100); $tasks->discover(100);
        $this->assertSame(1,DB::table('merchant_processing_tasks')->where('kind','payout_funding')->where('subject_id',$r->id)->count());
        $this->assertSame('merchant-funding-ethereum',DB::table('merchant_processing_tasks')->where('kind','payout_funding')->value('queue'));
        $this->assertSame('retry',app(MerchantFundingExecutor::class)->process($r->id));
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
    }

    public function test_auto_uses_threshold_and_target_and_off_cancels_unclaimed_request(): void
    {
        $this->service()->configure(1,'ethereum','USDT','30','100',true);
        $this->assertSame(1,$this->service()->registerDue(100));
        $this->assertSame(0,$this->service()->registerDue(100));
        $r=DB::table('merchant_funding_requests')->first();
        $this->assertSame('checking',$r->state);
        $this->balance('17000000');
        $this->assertSame('retry',app(MerchantFundingExecutor::class)->process($r->id));
        $this->assertSame('83000000',$this->requestState($r->id)->amount_units);
        $this->assertSame('planned',$this->requestState($r->id)->state);
        $this->service()->disable(1,'ethereum','USDT');
        $this->assertSame('cancelled',$this->requestState($r->id)->state);
        $this->assertNull($this->requestState($r->id)->active_wallet_id);
        $this->assertSame(0,$this->service()->registerDue(100));
    }

    public function test_auto_above_threshold_does_not_create_spend(): void
    {
        $this->service()->configure(1,'ethereum','USDT','30','100',true);
        $this->service()->registerDue(10);
        $r=DB::table('merchant_funding_requests')->first();
        $this->balance('30000000');
        $this->assertSame('done',app(MerchantFundingExecutor::class)->process($r->id));
        $this->assertSame('not_needed',$this->requestState($r->id)->state);
        $this->assertNull($this->requestState($r->id)->amount_units);
        $this->assertSame(0,DB::table('merchant_funding_transfers')->count());
    }

    public function test_auto_refuses_state_older_than_last_finalized_funding(): void
    {
        $previous=$this->manual();
        DB::table('merchant_funding_requests')->where('id',$previous->id)->update(['state'=>'confirmed','active_wallet_id'=>null,'finalized_block'=>205]);
        $this->service()->configure(1,'ethereum','USDT','30','100',true);
        $this->service()->registerDue(10);
        $r=DB::table('merchant_funding_requests')->where('kind','auto')->first();
        $this->balance('0',200);
        $this->assertSame('retry',app(MerchantFundingExecutor::class)->process($r->id));
        $this->assertSame('checking',$this->requestState($r->id)->state);
        $this->assertNull($this->requestState($r->id)->amount_units);
    }

    public function test_claim_reserves_network_fee_and_unpaid_service_fee(): void
    {
        $r=$this->manual('all','100');
        DB::table('merchant_fee_accounts')->insert(['id'=>1,'merchant_id'=>1,'main_wallet_id'=>2,'network'=>'ethereum','asset'=>'USDT',
            'decimals'=>6,'main_address'=>'0x'.str_repeat('4',40),'sweep_remainder'=>0,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('merchant_fee_entries')->insert(['fee_account_id'=>1,'source_type'=>'main_event','source_id'=>'999',
            'evidence_hash'=>str_repeat('a',64),'classification'=>'external','rate_bps'=>50,'base_units'=>'100000000',
            'fee_units'=>'500000','carry_before'=>0,'carry_after'=>0,'state'=>'pending','created_at'=>now(),'updated_at'=>now()]);
        config(['merchant_processing.funding_execution'=>true]);
        [$g,$e,$executor]=$this->mocks();
        $this->reject(fn()=>$executor->process($r->id),'Merchant fee reserve insufficient.');
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
        $this->assertSame('planned',$this->requestState($r->id)->state);
    }

    public function test_lost_rpc_reply_never_rebroadcasts_and_only_exact_finality_releases_sender(): void
    {
        $r=$this->manual(); [$g,$proof,$executor]=$this->mocks();
        $hash='0x'.str_repeat('a',64); $unsigned='0x0102'; $signature='0x'.str_repeat('b',130);
        $g->shouldReceive('sign')->once()->withArgs(fn($i,$key)=>$i['recipient']==='0x'.str_repeat('6',40) && $i['amount']==='10')->andReturn(compact('unsigned','signature','hash'));
        $g->shouldReceive('verify')->once()->andReturn(['verified'=>true,'hash'=>$hash]);
        $g->shouldReceive('broadcastFunding')->once()->andReturnUsing(function () use ($hash) {
            $row=DB::table('outgoing_transfer_attempts')->first();
            $this->assertSame('funding_unknown',$row->status); $this->assertSame($hash,$row->tx_hash);
            $this->assertSame(0,DB::transactionLevel());
            $this->assertNotNull(DB::table('merchant_funding_transfers')->value('broadcast_claimed_at'));
            throw new \RuntimeException('lost reply');
        });
        $proof->shouldReceive('finalizedAccountingEvidence')->twice()->withArgs(fn($row)=>$row->tx_hash===$hash && $row->amount==='10')
            ->andReturn(null,['status'=>'confirmed','fee_units'=>'80','block_number'=>210,'block_hash'=>str_repeat('c',64)]);
        config(['merchant_processing.funding_execution'=>true]);
        $this->assertSame('retry',$executor->process($r->id));
        $this->assertFalse($this->service()->cancel(1,$r->id));
        $this->assertSame('retry',$executor->process($r->id));
        $this->assertSame('retry',$executor->process($r->id));
        $this->assertSame('funding_signed',DB::table('outgoing_transfer_attempts')->value('status'));
        config(['merchant_processing.funding_broadcast'=>true]);
        $this->assertSame('retry',$executor->process($r->id));
        $this->assertSame('retry',$executor->process($r->id));
        $this->assertNotNull(DB::table('outgoing_transfer_attempts')->value('active_sender'));
        $this->assertSame('done',$executor->process($r->id));
        $this->assertSame('done',$executor->process($r->id));
        $this->assertSame('confirmed',$this->requestState($r->id)->state);
        $this->assertEquals(210,$this->requestState($r->id)->finalized_block);
        $this->assertNull(DB::table('outgoing_transfer_attempts')->value('active_sender'));
        $this->assertNull(DB::table('merchant_funding_transfers')->value('signed_payload'));
        $this->assertSame(0,DB::table('merchant_fee_entries')->count());
    }

    public function test_native_funding_preserves_network_fee(): void
    {
        $r=$this->service()->manual(1,'ethereum','ETH','0.00000000000000095','native');
        config(['merchant_processing.funding_execution'=>true]);
        [$g,$e,$executor]=$this->mocks();
        $this->reject(fn()=>$executor->process($r->id),'Insufficient funds for amount or network fee.');
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
    }

    public function test_failed_finalized_automatic_funding_stays_in_review(): void
    {
        $this->service()->configure(1,'ethereum','USDT','30','50',true);
        $this->service()->registerDue(10);
        $r=DB::table('merchant_funding_requests')->first();
        $this->balance('0');
        [$g,$proof,$executor]=$this->mocks();
        $hash='0x'.str_repeat('d',64); $unsigned='0x0102'; $signature='0x'.str_repeat('b',130);
        $g->shouldReceive('sign')->once()->andReturn(compact('unsigned','signature','hash'));
        $g->shouldReceive('verify')->once()->andReturn(['verified'=>true,'hash'=>$hash]);
        $g->shouldReceive('broadcastFunding')->once()->andReturn(['status'=>'submitted','hash'=>$hash]);
        $proof->shouldReceive('finalizedAccountingEvidence')->once()->andReturn([
            'status'=>'failed','fee_units'=>'80','block_number'=>210,'block_hash'=>str_repeat('c',64)]);
        config(['merchant_processing.funding_execution'=>true,'merchant_processing.funding_broadcast'=>true]);
        for ($i=0;$i<4;++$i) $this->assertSame('retry',$executor->process($r->id));
        $this->assertSame('review',$executor->process($r->id));
        $this->assertSame('review',$this->requestState($r->id)->state);
        $this->assertNotNull($this->requestState($r->id)->active_wallet_id);
        $this->assertNull(DB::table('outgoing_transfer_attempts')->value('active_sender'));
        $this->assertSame('failed',DB::table('outgoing_transfer_attempts')->value('status'));
        $this->assertSame('review',$executor->process($r->id));
    }

    public function test_automatic_old_plan_is_rechecked_before_any_signing(): void
    {
        $this->service()->configure(1,'ethereum','USDT','30','100',true);
        $this->service()->registerDue(10);
        $r=DB::table('merchant_funding_requests')->first();
        $this->balance('10000000');
        $this->assertSame('retry',app(MerchantFundingExecutor::class)->process($r->id));
        DB::table('merchant_funding_requests')->where('id',$r->id)->update(['updated_at'=>now()->subMinutes(3)]);
        config(['merchant_processing.funding_execution'=>true]);
        $this->assertSame('retry',app(MerchantFundingExecutor::class)->process($r->id));
        $this->assertSame('checking',$this->requestState($r->id)->state);
        $this->assertNull($this->requestState($r->id)->amount_units);
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
    }
}
