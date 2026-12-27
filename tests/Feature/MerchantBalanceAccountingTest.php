<?php

namespace Tests\Feature;

use App\Services\Operations\MerchantDepositProcessor;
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

final class MerchantBalanceAccountingTest extends TestCase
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
            'database.connections.merchant_balance_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'merchant_processing.enabled' => true,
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
        DB::purge('merchant_balance_test');
        DB::setDefaultConnection('merchant_balance_test');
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
            DB::purge('merchant_balance_test');
            DB::setDefaultConnection($this->previous);
        }
        parent::tearDown();
    }


    private function provider(): \Mockery\MockInterface
    {
        $p=\Mockery::mock(MerchantBalanceProvider::class);
        $this->app->instance(MerchantBalanceProvider::class,$p);
        return $p;
    }

    private function quoteProvider(string $token='100000000',string $native='1000',string $fee='100'): \Mockery\MockInterface
    {
        $p=\Mockery::mock(MerchantSweepQuoteProvider::class);
        $p->shouldReceive('quote')->andReturnUsing(fn($network,$asset,$from,$to,$amount)=>OutgoingPreflight::describe(
            $network,$asset,TransferEvidence::units($amount,$asset==='ETH'?18:6),$asset==='ETH'?$native:$token,$native,$fee));
        $this->app->instance(MerchantSweepQuoteProvider::class,$p);
        return $p;
    }

    private function reserve(string $id,string $asset='USDT',string $amount='60',int $merchant=1,int $wallet=3): object
    {
        return app(MerchantPayoutReservations::class)->reserve($merchant,$wallet,$id,$asset,$amount,'0x'.str_repeat('8',40));
    }

    private function rejected(callable $fn,string $message): void
    {
        try { $fn(); $this->fail('Expected operation to be refused.'); }
        catch (\RuntimeException $e) { $this->assertSame($message,$e->getMessage()); }
    }

    private function row(string $asset='USDT'): array
    {
        return collect(app(MerchantBalanceReport::class)->report(1))->first(fn($r)=>$r['network']==='ethereum' && $r['asset']===$asset);
    }

    public function test_refresh_and_reservation_are_disabled_by_default(): void
    {
        $this->provider()->shouldNotReceive('read');
        $p=\Mockery::mock(MerchantSweepQuoteProvider::class); $p->shouldNotReceive('quote');
        $this->app->instance(MerchantSweepQuoteProvider::class,$p);
        $this->rejected(fn()=>app(MerchantBalanceRefresh::class)->request(1,3,'USDT'),'Balance refresh disabled.');
        $this->rejected(fn()=>$this->reserve('A'),'Payout reservations disabled or invalid context.');
        $this->assertSame(0,DB::table('merchant_balance_refreshes')->count());
        $this->assertSame(0,DB::table('merchant_payout_reservations')->count());
        $this->assertNull($this->row()['observed_total_units']);
    }

    public function test_refresh_requests_discovered_once_and_replay_does_not_read_again(): void
    {
        config(['merchant_processing.balance_refresh'=>true]);
        $provider=$this->provider();
        $provider->shouldReceive('read')->once()->with('ethereum','USDT','0x'.str_repeat('6',40))->andReturn('123456789');
        $refresh=app(MerchantBalanceRefresh::class);
        $id=$refresh->request(1,3,'USDT');
        $this->assertSame($id,$refresh->request(1,3,'USDT'));
        app(MerchantProcessingTasks::class)->discover(100);
        app(MerchantProcessingTasks::class)->discover(100);
        $this->assertSame(1,DB::table('merchant_processing_tasks')->where('kind','balance_refresh')->where('subject_id',$id)->count());
        $this->assertSame('done',$refresh->process($id));
        $this->assertSame('done',$refresh->process($id));
        $this->assertSame('123456789',DB::table('merchant_wallet_balance_snapshots')->value('balance_units'));
        $this->assertSame('123456789',$this->row()['payout_observed_units']);
        $this->assertNull($this->row()['observed_total_units']);
        $this->assertNotSame($id,$refresh->request(1,3,'USDT'));
    }

    public function test_missing_and_stale_balances_are_not_zero_and_roles_sum_once(): void
    {
        config(['merchant_processing.balance_refresh'=>true]);
        $provider=$this->provider();
        $provider->shouldReceive('read')->with('ethereum','USDT',$this->address)->once()->andReturn('10');
        $provider->shouldReceive('read')->with('ethereum','USDT','0x'.str_repeat('4',40))->once()->andReturn('20');
        $provider->shouldReceive('read')->with('ethereum','USDT','0x'.str_repeat('6',40))->once()->andReturn('30');
        $refresh=app(MerchantBalanceRefresh::class);
        foreach ([1,2,3] as $wallet) $this->assertSame('done',$refresh->process($refresh->request(1,$wallet,'USDT')));
        $row=$this->row();
        $this->assertSame('60',$row['observed_total_units']);
        $this->assertSame('10',$row['deposit_observed_units']);
        $this->assertSame('20',$row['main_observed_units']);
        $this->assertSame('30',$row['payout_observed_units']);
        $this->travel(121)->seconds();
        $this->assertNull($this->row()['observed_total_units']);
        $this->assertNull($this->row()['payout_available_estimate_units']);
        $this->travelBack();
    }

    public function test_refresh_failure_preserves_previous_observation_and_pending_request(): void
    {
        config(['merchant_processing.balance_refresh'=>true]);
        $provider=$this->provider();
        $provider->shouldReceive('read')->once()->andReturn('100');
        $provider->shouldReceive('read')->once()->andThrow(new \RuntimeException('provider unavailable'));
        $refresh=app(MerchantBalanceRefresh::class);
        $this->assertSame('done',$refresh->process($refresh->request(1,3,'USDT')));
        $id=$refresh->request(1,3,'USDT');
        $this->rejected(fn()=>$refresh->process($id),'provider unavailable');
        $this->assertSame('100',DB::table('merchant_wallet_balance_snapshots')->value('balance_units'));
        $this->assertSame('pending',DB::table('merchant_balance_refreshes')->where('id',$id)->value('state'));
    }

    public function test_wallet_collision_or_changed_identity_cannot_refresh(): void
    {
        config(['merchant_processing.balance_refresh'=>true]);
        $this->provider()->shouldNotReceive('read');
        $refresh=app(MerchantBalanceRefresh::class);
        $this->rejected(fn()=>$refresh->request(2,3,'USDT'),'Wallet unavailable.');
        $id=$refresh->request(1,3,'USDT');
        DB::table('wallets')->insert(['network'=>'ethereum','number'=>'0x'.str_repeat('6',40)]);
        $this->assertSame('review',$refresh->process($id));
        $this->assertSame(0,DB::table('merchant_wallet_balance_snapshots')->count());
    }

    public function test_two_payouts_cannot_reuse_same_principal_and_replay_is_idempotent(): void
    {
        config(['merchant_processing.payout_reservations'=>true]);
        $this->quoteProvider();
        $a=$this->reserve('A');
        $this->assertSame('60000000',$a->amount_units);
        $this->assertSame('100',$a->network_fee_units);
        $this->assertSame($a->id,$this->reserve('A','USDT','60.000000')->id);
        $this->rejected(fn()=>$this->reserve('A','USDT','61'),'Payout reservation identity conflict.');
        $this->rejected(fn()=>$this->reserve('B','USDT','60'),'Insufficient unreserved payout balance.');
        $b=$this->reserve('B','USDT','40');
        $this->assertSame('40000000',$b->amount_units);
        $this->assertSame(2,DB::table('merchant_payout_reservations')->count());
        $this->assertSame('100000000',$this->row()['payout_reserved_units']);
        $this->assertSame('200',$this->row('ETH')['gas_reserved_units']);
    }

    public function test_token_payouts_share_native_gas_and_native_payout_principal(): void
    {
        config(['merchant_processing.payout_reservations'=>true]);
        $this->quoteProvider('100000000','250','100');
        $this->reserve('A','USDT','10');
        $this->reserve('B','USDC','10');
        $this->rejected(fn()=>$this->reserve('C','USDT','10'),'Insufficient unreserved payout balance.');
        $this->rejected(fn()=>$this->reserve('D','ETH','0.000000000000000001'),'Insufficient unreserved payout balance.');
        $this->assertSame(2,DB::table('merchant_payout_reservations')->count());
    }

    public function test_hold_blocks_legacy_senders_even_disabled_and_scoped_cancel_is_idempotent(): void
    {
        config(['merchant_processing.payout_reservations'=>true]);
        $this->quoteProvider();
        $a=$this->reserve('A');
        config(['merchant_processing.payout_reservations'=>false]);
        $wallet=DB::table('merchant_wallets')->where('id',3)->first();
        $this->rejected(fn()=>DB::transaction(fn()=>MerchantPayoutReservations::guardWallet($wallet)),'Wallet has a reserved payout.');
        $this->assertFalse(app(MerchantPayoutReservations::class)->cancel(2,$a->id));
        $this->assertTrue(app(MerchantPayoutReservations::class)->cancel(1,$a->id));
        $this->assertTrue(app(MerchantPayoutReservations::class)->cancel(1,$a->id));
        DB::transaction(fn()=>MerchantPayoutReservations::guardWallet($wallet));
        config(['merchant_processing.payout_reservations'=>true]);
        $this->assertSame('cancelled',$this->reserve('A')->state);
        $this->assertSame('held',$this->reserve('B')->state);
    }

    private function outgoing(string $state='processing'): void
    {
        $sender='0x'.str_repeat('6',40);
        DB::table('outgoing_transfer_attempts')->insert([
            'id'=>(string)Str::uuid(),'user_id'=>null,'source'=>'manual','merchant_id'=>1,
            'wallet_type'=>'merchant_wallet','wallet_id'=>3,'network'=>'ethereum','sender'=>$sender,
            'recipient'=>'0x'.str_repeat('8',40),'asset'=>'USDT','amount'=>'1','request_hash'=>str_repeat('a',64),
            'status'=>$state,'active_sender'=>$state==='confirmed'?null:hash('sha256','ethereum:'.$sender),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    public function test_active_outgoing_and_other_merchant_cannot_reserve(): void
    {
        config(['merchant_processing.payout_reservations'=>true]);
        $this->outgoing('unknown');
        $p=\Mockery::mock(MerchantSweepQuoteProvider::class); $p->shouldNotReceive('quote');
        $this->app->instance(MerchantSweepQuoteProvider::class,$p);
        $this->rejected(fn()=>$this->reserve('A'),'Sender has unresolved outgoing transfer.');
        $this->rejected(fn()=>$this->reserve('B','USDT','1',2,3),'Payout wallet unavailable.');
        $this->assertSame(0,DB::table('merchant_payout_reservations')->count());
    }

    public function test_completed_outgoing_during_rpc_invalidates_quote_fence(): void
    {
        config(['merchant_processing.payout_reservations'=>true]);
        $p=\Mockery::mock(MerchantSweepQuoteProvider::class);
        $p->shouldReceive('quote')->once()->andReturnUsing(function () {
            $this->assertSame(0,DB::transactionLevel());
            $this->outgoing('confirmed');
            return OutgoingPreflight::describe('ethereum','USDT','60000000','100000000','1000','100');
        });
        $this->app->instance(MerchantSweepQuoteProvider::class,$p);
        $this->rejected(fn()=>$this->reserve('A'),'Payout quote expired or sender changed.');
        $this->assertSame(0,DB::table('merchant_payout_reservations')->count());
    }

    public function test_payout_quote_expiry_rejects_reservation(): void
    {
        config(['merchant_processing.payout_reservations'=>true]);
        $p=\Mockery::mock(MerchantSweepQuoteProvider::class);
        $p->shouldReceive('quote')->once()->andReturnUsing(function () {
            $this->travel(31)->seconds();
            return OutgoingPreflight::describe('ethereum','USDT','60000000','100000000','1000','100');
        });
        $this->app->instance(MerchantSweepQuoteProvider::class,$p);
        try { $this->rejected(fn()=>$this->reserve('A'),'Payout quote expired or sender changed.'); }
        finally { $this->travelBack(); }
        $this->assertSame(0,DB::table('merchant_payout_reservations')->count());
    }

    public function test_tron_and_ethereum_usdt_have_separate_reserves(): void
    {
        config(['merchant_processing.payout_reservations'=>true]);
        DB::table('merchant_wallets')->insert(['id'=>5,'merchant_id'=>1,'network'=>'tron',
            'number'=>'TD5gsCwxykWsLN9aPrq2TAfNjByuZKYp4E','status'=>2,'private_key'=>'fake-encrypted-wallet']);
        $this->quoteProvider();
        $this->reserve('ETH-A','USDT','60');
        $tron=app(MerchantPayoutReservations::class)->reserve(1,5,'TRON-A','USDT','60','TBXSw8fM4jpQkGc6zZjsVABFpVN7UvXPdV');
        $this->assertSame('tron',$tron->network);
        $this->assertSame('TRX',$tron->native_asset);
        $this->assertSame('60000000',$tron->amount_units);
        $rows=collect(app(MerchantBalanceReport::class)->report(1));
        $this->assertSame('60000000',$rows->first(fn($r)=>$r['network']==='tron' && $r['asset']==='USDT')['payout_reserved_units']);
        $this->assertSame('60000000',$this->row()['payout_reserved_units']);
        $this->assertSame('100',$rows->first(fn($r)=>$r['network']==='tron' && $r['asset']==='TRX')['gas_reserved_units']);
    }

    public function test_report_estimate_subtracts_holds_and_unknown_outgoing_invalidates_observation(): void
    {
        config(['merchant_processing.balance_refresh'=>true,'merchant_processing.payout_reservations'=>true]);
        $p=$this->provider();
        $p->shouldReceive('read')->once()->with('ethereum','USDT','0x'.str_repeat('6',40))->andReturn('100000000');
        $p->shouldReceive('read')->once()->with('ethereum','ETH','0x'.str_repeat('6',40))->andReturn('1000');
        $refresh=app(MerchantBalanceRefresh::class);
        foreach (['USDT','ETH'] as $asset) $this->assertSame('done',$refresh->process($refresh->request(1,3,$asset)));
        $this->quoteProvider();
        $this->reserve('A','USDT','60');
        $this->assertSame('40000000',$this->row()['payout_available_estimate_units']);
        $this->assertSame('900',$this->row('ETH')['payout_available_estimate_units']);
        // Simulate out-of-band journal corruption: report must not promise a spendable balance.
        $this->outgoing('unknown');
        $this->assertNull($this->row()['payout_available_estimate_units']);
        $this->assertSame(1,$this->row()['outgoing_count']);
    }
}
