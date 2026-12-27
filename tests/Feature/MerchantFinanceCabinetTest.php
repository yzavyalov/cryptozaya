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
use App\Models\User;
use App\Services\Security\SecurityQuestionService;
use App\Services\Merchants\MerchantWalletProvisioning;
use App\Services\Merchants\MerchantFinanceHistory;
use App\Services\Ethereum\EthereumService;
use Illuminate\Support\Facades\Hash;

final class MerchantFinanceCabinetTest extends TestCase
{
    private ?string $previous = null;
    private const PASSWORD = 'finance-test-password';
    private string $address = '0x1111111111111111111111111111111111111111';
    private string $sender = '0x2222222222222222222222222222222222222222';

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is required.');
        $this->previous = DB::getDefaultConnection();
        config([
            'database.connections.merchant_finance_test' => [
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
            'session.driver' => 'array',
            'wallet_crypto.key' => 'local-test-envelope-secret',
        ]);
        DB::purge('merchant_finance_test');
        DB::setDefaultConnection('merchant_finance_test');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        Http::fake();
        Http::preventStrayRequests();

        Schema::create('users', fn (Blueprint $t) => $t->id());
        Schema::create('merchants', function (Blueprint $t) {
            $t->id(); $t->integer('status'); $t->string('name')->default('Test merchant');
        });
        Schema::create('merchant_user',function(Blueprint $t){$t->id();$t->unsignedBigInteger('merchant_id');$t->unsignedBigInteger('user_id');});
        Schema::create('wallets', function (Blueprint $t) {
            $t->id(); $t->string('network'); $t->string('number');
        });
        Schema::create('merchant_wallets', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('merchant_id'); $t->string('network'); $t->string('number');
            $t->integer('status'); $t->text('private_key')->nullable(); $t->string('hex')->nullable(); $t->string('public_key')->nullable(); $t->timestamps(); $t->string('merchant_transaction_id')->nullable(); $t->string('merchant_user_id')->nullable();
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
            '2026_12_27_170000_create_merchant_payout_requests.php',
        ] as $migration) (require database_path('migrations/'.$migration))->up();

        DB::table('merchants')->insert([['id'=>1,'status'=>2,'name'=>'Own merchant'],['id'=>2,'status'=>2,'name'=>'Other merchant'],['id'=>3,'status'=>1,'name'=>'New merchant']]);
        DB::table('merchant_user')->insert([['merchant_id'=>1,'user_id'=>10],['merchant_id'=>2,'user_id'=>20],['merchant_id'=>3,'user_id'=>10]]);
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
        $user=new User(['name'=>'Cabinet owner','email'=>'finance@example.test','password'=>Hash::make(self::PASSWORD)]);
        $user->id=10; $user->setRelation('roles',collect());
        $this->actingAs($user,'web')->withSession(['security_verified_user_id'=>10]);
        $security=\Mockery::mock(SecurityQuestionService::class);
        $security->shouldReceive('isConfigured')->andReturn(true);
        $this->app->instance(SecurityQuestionService::class,$security);
    }

    protected function tearDown(): void
    {
        if ($this->previous !== null) {
            DB::purge('merchant_finance_test');
            DB::setDefaultConnection($this->previous);
        }
        parent::tearDown();
    }


    private function url(string $action,int $merchant=1): string
    {
        return '/my-merchants/'.$merchant.'/finance/funding/'.$action;
    }

    private function manual(array $overrides=[]): array
    {
        return $overrides+['password'=>self::PASSWORD,'pair'=>'ethereum:USDT','amount'=>'10.125001','request_key'=>(string)Str::uuid()];
    }

    public function test_finance_pages_render_without_other_wallets_or_keys_and_no_http(): void
    {
        $this->get('/my-merchants/1/finance')->assertOk()->assertSee('Unknown')->assertSee('Main wallet')
            ->assertSee('0x'.str_repeat('4',40))->assertDontSee('0x'.str_repeat('7',40))->assertDontSee('fake-encrypted-wallet');
        foreach (['funding','deposits','payouts','fees','ledger'] as $tab) $this->get('/my-merchants/1/finance?tab='.$tab)->assertOk();
        $this->get('/my-merchants/2/finance')->assertNotFound();
        $this->get('/my-merchants/1/finance?tab=invalid')->assertNotFound();
        Http::assertNothingSent();
        $this->assertSame(0,DB::table('merchant_funding_requests')->count());
        $this->assertSame(0,DB::table('merchant_balance_refreshes')->count());
    }

    public function test_history_is_scoped_and_deposit_requested_is_not_received_amount(): void
    {
        $base=DB::table('merchant_transactions')->where('id',1)->first();
        $other=(array)$base; $other['id']=2; $other['merchant_id']=2; $other['merchant_system_transaction_id']='OTHER-ORDER';
        DB::table('merchant_transactions')->insert($other);
        DB::table('incoming_transfer_events')->insert(['id'=>1,'network'=>'ethereum','asset'=>'USDT','tx_hash'=>str_repeat('c',64),
            'event_key'=>'log:0','block_hash'=>str_repeat('d',64),'block_number'=>101,'sender'=>$this->sender,'recipient'=>$this->address,
            'amount_units'=>'40000001','decimals'=>6,'payload_hash'=>str_repeat('e',64),'status'=>'credited','created_at'=>now(),'updated_at'=>now()]);
        DB::table('incoming_transfer_credits')->insert(['incoming_transfer_event_id'=>1,'wallet_type'=>'merchant','wallet_id'=>1,
            'merchant_id'=>1,'merchant_transaction_id'=>1,'network'=>'ethereum','asset'=>'USDT','amount_units'=>'40000001','decimals'=>6]);
        $page=$this->get('/my-merchants/1/finance?tab=deposits')->assertOk()->assertSee('order-1')->assertSee('40.000001')
            ->assertSee('partially_paid')->assertDontSee('OTHER-ORDER');
        $this->assertStringContainsString('no-store',$page->headers->get('Cache-Control'));
        Http::assertNothingSent();
    }

    public function test_disabled_flags_refuse_new_funding_and_refresh(): void
    {
        config(['merchant_processing.enabled'=>false]);
        $this->post($this->url('manual'),$this->manual())->assertStatus(503);
        $this->post('/my-merchants/1/finance/refresh',['wallet_id'=>2,'asset'=>'USDT'])->assertStatus(503);
        $this->assertSame(0,DB::table('merchant_funding_requests')->count());
        $this->assertSame(0,DB::table('merchant_balance_refreshes')->count());
        Http::assertNothingSent();
    }

    public function test_manual_funding_uses_fixed_wallets_and_replays_exact_request(): void
    {
        $data=$this->manual(['recipient'=>'0x'.str_repeat('7',40),'wallet_id'=>4]);
        $this->post($this->url('manual'),$data)->assertRedirect();
        $this->post($this->url('manual'),$data)->assertRedirect();
        $this->assertSame(1,DB::table('merchant_funding_requests')->count());
        $r=DB::table('merchant_funding_requests')->first();
        $this->assertSame('10125001',$r->amount_units);
        $this->assertSame('planned',$r->state);
        $this->assertEquals(2,$r->main_wallet_id);$this->assertEquals(3,$r->payout_wallet_id);
        $this->assertSame('0x'.str_repeat('6',40),$r->payout_address);
        $this->post($this->url('manual'),array_replace($data,['amount'=>'11']))->assertRedirect()->assertSessionHas('finance_notice');
        $this->assertSame('10125001',DB::table('merchant_funding_requests')->value('amount_units'));
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
        Http::assertNothingSent();
    }

    public function test_refresh_is_scoped_idempotent_and_never_calls_provider(): void
    {
        config(['merchant_processing.balance_refresh'=>true]);
        $url='/my-merchants/1/finance/refresh';
        $this->post($url,['wallet_id'=>2,'asset'=>'USDT'])->assertRedirect();
        $this->post($url,['wallet_id'=>2,'asset'=>'USDT'])->assertRedirect();
        $this->post($url,['wallet_id'=>4,'asset'=>'USDT'])->assertNotFound();
        $this->post($url,['wallet_id'=>2,'asset'=>'TRX'])->assertStatus(422);
        $this->assertSame(1,DB::table('merchant_balance_refreshes')->count());
        $this->assertSame('pending',DB::table('merchant_balance_refreshes')->value('state'));
        Http::assertNothingSent();
    }

    public function test_wrong_password_and_other_merchant_never_mutate_funding(): void
    {
        $this->post($this->url('manual'),$this->manual(['password'=>'wrong']))->assertForbidden();
        $this->post($this->url('manual',2),$this->manual())->assertNotFound();
        $this->post($this->url('manual'),$this->manual(['pair'=>'tron:USDC']))->assertStatus(422);
        $this->assertSame(0,DB::table('merchant_funding_requests')->count());
        try {
            app(MerchantFundingRequests::class)->manual(1,'ethereum','USDT','1','direct',20);
            $this->fail('Membership check should fail');
        } catch (\RuntimeException $e) { $this->assertSame('Merchant membership unavailable.',$e->getMessage()); }
        $this->assertSame(0,DB::table('merchant_funding_requests')->count());
    }

    public function test_stop_even_disabled_preserves_claims_and_rejects_stale_auto_form(): void
    {
        $data=['password'=>self::PASSWORD,'pair'=>'ethereum:USDT','minimum'=>'10','target'=>'20','automatic'=>'1','revision'=>'0'];
        $this->post($this->url('configure'),$data)->assertRedirect();
        $p=DB::table('merchant_funding_policies')->first();
        $this->assertEquals(1,$p->automatic);
        app(MerchantFundingRequests::class)->registerDue(10);
        $r=DB::table('merchant_funding_requests')->first();
        $this->assertSame('checking',$r->state);
        config(['merchant_processing.enabled'=>false]);
        $this->post($this->url('disable'),['password'=>self::PASSWORD,'pair'=>'ethereum:USDT'])->assertRedirect();
        $this->assertEquals(0,DB::table('merchant_funding_policies')->value('automatic'));
        $this->assertSame('cancelled',DB::table('merchant_funding_requests')->where('id',$r->id)->value('state'));
        config(['merchant_processing.enabled'=>true]);
        $this->post($this->url('configure'),array_replace($data,['revision'=>'1']))->assertRedirect();
        $this->assertEquals(0,DB::table('merchant_funding_policies')->value('automatic'));
        $this->assertEquals(2,DB::table('merchant_funding_policies')->value('revision'));
        Http::assertNothingSent();
    }

    public function test_manual_request_cancel_while_disabled_and_claimed_request_not_cancelled(): void
    {
        $this->post($this->url('manual'),$this->manual())->assertRedirect();
        $r=DB::table('merchant_funding_requests')->first();
        DB::table('merchant_funding_requests')->where('id',$r->id)->update(['state'=>'paying']);
        $data=['password'=>self::PASSWORD,'request_id'=>$r->id];
        config(['merchant_processing.enabled'=>false]);
        $this->post($this->url('cancel'),$data)->assertStatus(409);
        $this->assertSame('paying',DB::table('merchant_funding_requests')->value('state'));
        DB::table('merchant_funding_requests')->where('id',$r->id)->update(['state'=>'planned']);
        $this->post($this->url('cancel'),$data)->assertRedirect();
        $this->assertSame('cancelled',DB::table('merchant_funding_requests')->value('state'));
        $this->assertNull(DB::table('merchant_funding_requests')->value('active_wallet_id'));
    }

    public function test_wallet_provisioning_is_owned_idempotent_and_never_returns_key(): void
    {
        $wallet='0x'.str_repeat('a',40);
        $gateway=\Mockery::mock(EthereumService::class);
        $gateway->shouldReceive('createWallet')->once()->andReturn(['address'=>$wallet,'hex'=>$wallet,'publicKey'=>'0x04'.str_repeat('b',128),
            'encrypted_private_key'=>['iv'=>str_repeat('c',24),'tag'=>str_repeat('d',32),'content'=>str_repeat('e',132)]]);
        $this->app->instance(EthereumService::class,$gateway);
        $url='/my-merchants/3/finance/wallet';
        $data=['password'=>self::PASSWORD,'network'=>'ethereum','role'=>'3'];
        $this->post($url,array_replace($data,['password'=>'wrong']))->assertForbidden();
        $this->post('/my-merchants/2/finance/wallet',$data)->assertNotFound();
        $this->post($url,$data)->assertRedirect();
        $this->post($url,$data)->assertRedirect();
        $this->assertSame(1,DB::table('merchant_wallets')->where('merchant_id',3)->count());
        $w=DB::table('merchant_wallets')->where('merchant_id',3)->first();
        $this->assertSame($wallet,$w->number);
        $this->assertStringStartsWith('v2:',$w->private_key);
        $this->get('/my-merchants/3/finance')->assertOk()->assertSee($wallet)->assertDontSee($w->private_key);
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
        Http::assertNothingSent();
    }

    public function test_provisioning_collision_fails_without_inserting_new_wallet(): void
    {
        $wallet='0x'.str_repeat('4',40);
        $gateway=\Mockery::mock(EthereumService::class);
        $gateway->shouldReceive('createWallet')->once()->andReturn(['address'=>$wallet,'hex'=>$wallet,'publicKey'=>'0x04'.str_repeat('b',128),
            'encrypted_private_key'=>['iv'=>str_repeat('c',24),'tag'=>str_repeat('d',32),'content'=>str_repeat('e',132)]]);
        $this->app->instance(EthereumService::class,$gateway);
        $this->post('/my-merchants/3/finance/wallet',['password'=>self::PASSWORD,'network'=>'ethereum','role'=>'3'])
            ->assertRedirect()->assertSessionHas('finance_notice');
        $this->assertSame(0,DB::table('merchant_wallets')->where('merchant_id',3)->count());
    }
}
