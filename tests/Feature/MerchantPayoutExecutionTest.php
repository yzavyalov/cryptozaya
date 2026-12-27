<?php

namespace Tests\Feature;

use App\Services\Operations\MerchantDepositProcessor;
use App\Services\Operations\MerchantWithdrawalService;
use App\Services\Operations\Payouts\MerchantPayoutExecutor;
use App\Services\Operations\Payouts\MerchantPayoutRequests;
use App\Services\Operations\Ledger\MerchantLedgerCheckpoints;
use App\Models\Merchant;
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

final class MerchantPayoutExecutionTest extends TestCase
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
            'database.connections.merchant_payout_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'merchant_processing.enabled' => true,
            'merchant_processing.financial_ledger' => true,
            'merchant_processing.funding_planning' => true,
            'merchant_processing.funding_execution' => false,
            'merchant_processing.funding_broadcast' => false,
            'merchant_processing.balance_refresh' => false,
            'merchant_processing.payout_reservations' => true,
            'merchant_processing.payout_intake' => true,
            'merchant_processing.payout_execution' => true,
            'merchant_processing.payout_broadcast' => false,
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
        DB::purge('merchant_payout_test');
        DB::setDefaultConnection('merchant_payout_test');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        Http::preventStrayRequests();

        Schema::create('users', fn (Blueprint $t) => $t->id());
        Schema::create('merchants', function (Blueprint $t) {
            $t->id(); $t->integer('status'); $t->string('token')->nullable();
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
            '2026_12_27_170000_create_merchant_payout_requests.php',
        ] as $migration) (require database_path('migrations/'.$migration))->up();

        DB::table('merchants')->insert([['id'=>1,'status'=>2,'token'=>hash('sha256','payout-test-1')],['id'=>2,'status'=>2,'token'=>hash('sha256','payout-test-2')]]);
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
            DB::purge('merchant_payout_test');
            DB::setDefaultConnection($this->previous);
        }
        parent::tearDown();
    }


    private function open(int $wallet=3,int $merchant=1): void
    {
        $w=DB::table('merchant_wallets')->where('id',$wallet)->first();
        $p=\Mockery::mock(MerchantFinalizedBalanceProvider::class);
        $p->shouldReceive('read')->once()->with($w->network,$w->number)->andReturn([
            'network'=>$w->network,'address'=>$w->number,'block_number'=>100,'block_hash'=>str_repeat('a',64),
            'method'=>'ethereum_finalized_hash','balances'=>['ETH'=>'1000000000000000000','USDT'=>'100000000','USDC'=>'0']]);
        $this->app->instance(MerchantFinalizedBalanceProvider::class,$p);
        $s=app(MerchantLedgerCheckpoints::class);
        $id=$s->request($merchant,$wallet,'opening');
        $this->assertSame('done',$s->process($id));
        $this->assertSame('done',$s->approve($merchant,$id));
    }

    private function data(string $key='payout-1',string $amount='10'): array
    {
        return ['address'=>'0x'.str_repeat('8',40),'amount'=>$amount,'currency'=>'USDT (erc20)','user_id'=>17,'transaction_id'=>$key];
    }

    private function submit(string $key='payout-1',string $amount='10'): object
    {
        $res=app(MerchantWithdrawalService::class)->withdraw(Merchant::findOrFail(1),$this->data($key,$amount));
        $this->assertSame(202,$res->getStatusCode());
        $this->assertSame('queued',$res->getData()->status);
        return DB::table('merchant_payout_requests')->where('id',$res->getData()->operation_id)->first();
    }

    private function state(string $id): object
    {
        return DB::table('merchant_payout_requests')->where('id',$id)->first();
    }

    private function journal(string $id): ?object
    {
        return DB::table('outgoing_transfer_attempts')->where('id',$id)->first();
    }

    private function mocks(string $token='100000000',string $native='1000',string $fee='100'): array
    {
        $q=\Mockery::mock(MerchantSweepQuoteProvider::class);
        $q->shouldReceive('quote')->andReturnUsing(fn($network,$asset,$from,$to,$amount)=>OutgoingPreflight::describe(
            $network,$asset,TransferEvidence::units($amount,$asset==='ETH'?18:6),$asset==='ETH'?$native:$token,$native,$fee));
        $this->app->instance(MerchantSweepQuoteProvider::class,$q);
        $g=\Mockery::mock(MerchantSweepGateway::class);
        $e=\Mockery::mock(OutgoingReconciliationService::class);
        $this->app->instance(MerchantSweepGateway::class,$g);
        $this->app->instance(OutgoingReconciliationService::class,$e);
        return [$g,$e,app(MerchantPayoutExecutor::class)];
    }

    private function signed($g,string $digit='a'): string
    {
        $hash='0x'.str_repeat($digit,64); $unsigned='0x0102'; $signature='0x'.str_repeat('b',130);
        $g->shouldReceive('sign')->once()->withArgs(fn($i,$key)=>$i['recipient']==='0x'.str_repeat('8',40)
            && $i['amount']==='10' && $i['maxFeeUnits']==='100')->andReturn(compact('unsigned','signature','hash'));
        $g->shouldReceive('verify')->once()->andReturn(['verified'=>true,'hash'=>$hash]);
        return $hash;
    }

    private function proof(string $state='confirmed',string $fee='80',int $block=210): array
    {
        return ['status'=>$state,'fee_units'=>$fee,'block_number'=>$block,'block_hash'=>str_repeat('c',64)];
    }

    public function test_api_intake_disabled_no_legacy_fallback_and_requires_opening(): void
    {
        $owner=Merchant::findOrFail(1); $s=app(MerchantWithdrawalService::class);
        config(['merchant_processing.payout_intake'=>false]);
        $this->assertSame(503,$s->withdraw($owner,$this->data())->getStatusCode());
        config(['merchant_processing.payout_intake'=>true]);
        $this->assertSame(422,$s->withdraw($owner,$this->data())->getStatusCode());
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
        $this->assertSame(0,DB::table('merchant_payout_requests')->count());
        Http::assertNothingSent();
    }

    public function test_api_queued_replay_conflict_status_scoping_and_no_rpc(): void
    {
        $this->open();
        $headers=['Authorization'=>'Bearer payout-test-1'];
        $first=$this->postJson('/api/withdraw',$this->data(),$headers)->assertStatus(202)->assertJson(['status'=>'queued','reserved'=>false,'txHash'=>null]);
        $id=$first->json('operation_id');
        $this->postJson('/api/withdraw',$this->data('payout-1','10.00'),$headers)->assertStatus(202)->assertJson(['operation_id'=>$id]);
        $this->postJson('/api/withdraw',$this->data('payout-1','11'),$headers)->assertStatus(409)->assertJson(['code'=>'IDEMPOTENCY_CONFLICT']);
        config(['merchant_processing.payout_intake'=>false]);
        $this->postJson('/api/withdraw',$this->data(),$headers)->assertStatus(202)->assertJson(['operation_id'=>$id]);
        $this->getJson('/api/withdrawals/'.$id,$headers)->assertOk()->assertJson(['status'=>'queued','reserved'=>false]);
        $this->getJson('/api/withdrawals/'.$id,['Authorization'=>'Bearer payout-test-2'])->assertNotFound();
        $this->assertSame(1,DB::table('merchant_payout_requests')->count());
        $this->assertSame(0,DB::table('merchant_payout_reservations')->count());
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
        Http::assertNothingSent();
    }

    public function test_old_api_operation_replay_does_not_create_new_request(): void
    {
        $id=(string)Str::uuid(); $d=$this->data();
        $key=hash('sha256',json_encode([1,$d['transaction_id']],JSON_THROW_ON_ERROR));
        $fp=MerchantPayoutRequests::fingerprint($key,'17','ethereum','USDT',$d['address'],'10');
        DB::table('outgoing_transfer_attempts')->insert(['id'=>$id,'user_id'=>null,'source'=>'merchant_api','merchant_id'=>1,
            'merchant_request_key'=>$key,'wallet_type'=>'merchant_wallet','wallet_id'=>3,'network'=>'ethereum','asset'=>'USDT',
            'sender'=>'0x'.str_repeat('6',40),'recipient'=>$d['address'],'amount'=>'10','request_hash'=>$fp,'status'=>'unknown',
            'active_sender'=>hash('sha256','ethereum:'.'0x'.str_repeat('6',40)),'created_at'=>now(),'updated_at'=>now()]);
        $res=app(MerchantWithdrawalService::class)->withdraw(Merchant::findOrFail(1),$d);
        $this->assertSame(202,$res->getStatusCode());
        $this->assertSame($id,$res->getData()->operation_id);
        $this->assertSame(0,DB::table('merchant_payout_requests')->count());
        Http::assertNothingSent();
    }

    public function test_queue_discovery_is_idempotent_and_execution_disabled_keeps_unreserved(): void
    {
        $this->open(); $r=$this->submit();
        config(['merchant_processing.payout_execution'=>false]);
        $tasks=app(MerchantProcessingTasks::class); $tasks->discover(100);
        $this->assertSame(0,DB::table('merchant_processing_tasks')->where('kind','execute_payout')->count());
        $this->assertSame('retry',app(MerchantPayoutExecutor::class)->process($r->id));
        config(['merchant_processing.payout_execution'=>true]);
        $tasks->discover(100); $tasks->discover(100);
        $this->assertSame(1,DB::table('merchant_processing_tasks')->where('kind','execute_payout')->where('subject_id',$r->id)->count());
        $this->assertSame('merchant-payout-ethereum',DB::table('merchant_processing_tasks')->where('kind','execute_payout')->value('queue'));
        $this->assertSame(0,DB::table('merchant_payout_reservations')->count());
    }

    public function test_claim_attaches_hold_and_excludes_second_payout_on_same_sender(): void
    {
        $this->open(); $a=$this->submit('a'); $b=$this->submit('b');
        [$g,$proof,$executor]=$this->mocks();
        $this->assertSame('retry',$executor->process($a->id));
        $r=$this->state($a->id); $j=$this->journal($a->id);
        $this->assertSame('paying',$r->state);
        $this->assertSame('payout_signing',$j->status);
        $this->assertNotNull($j->active_sender);
        $hold=DB::table('merchant_payout_reservations')->where('id',$r->reservation_id)->first();
        $this->assertSame('attached',$hold->state);
        $this->assertSame($a->id,$hold->outgoing_transfer_id);
        $this->assertSame('10000000',$hold->amount_units);
        try { $executor->process($b->id); $this->fail('Concurrent sender should be refused.'); }
        catch (\RuntimeException $e) { $this->assertStringContainsString('unresolved outgoing',$e->getMessage()); }
        $this->assertSame('queued',$this->state($b->id)->state);
        $this->assertSame(1,DB::table('merchant_payout_reservations')->count());
        $this->assertSame(1,DB::table('outgoing_transfer_attempts')->count());
    }

    public function test_reservation_and_journal_rollback_together_if_attachment_fails(): void
    {
        $this->open(); $r=$this->submit();
        [$g,$proof,$executor]=$this->mocks();
        DB::table('outgoing_transfer_attempts')->insert(['id'=>(string)Str::uuid(),'user_id'=>null,'source'=>'merchant_api','merchant_id'=>2,
            'merchant_request_key'=>$r->request_key,'wallet_type'=>'merchant_wallet','wallet_id'=>4,'network'=>'ethereum','asset'=>'USDT',
            'sender'=>'0x'.str_repeat('7',40),'recipient'=>'0x'.str_repeat('8',40),'amount'=>'1','request_hash'=>str_repeat('a',64),
            'status'=>'failed','created_at'=>now(),'updated_at'=>now()]);
        try { $executor->process($r->id); $this->fail('Unique journal key should prevent claim.'); }
        catch (\Illuminate\Database\QueryException) { $this->assertTrue(true); }
        $this->assertSame('queued',$this->state($r->id)->state);
        $this->assertNull($this->state($r->id)->reservation_id);
        $this->assertNull($this->journal($r->id));
        $this->assertSame(0,DB::table('merchant_payout_reservations')->count());
    }

    public function test_exact_insufficient_funds_fails_without_hold_or_broadcast_and_enqueues_callback(): void
    {
        $this->open(); $r=$this->submit();
        [$g,$proof,$executor]=$this->mocks('9000000');
        $this->assertSame('done',$executor->process($r->id));
        $this->assertSame('failed',$this->state($r->id)->state);
        $this->assertSame('INSUFFICIENT_FUNDS',$this->state($r->id)->failure_code);
        $this->assertSame(0,DB::table('merchant_payout_reservations')->count());
        $this->assertNull($this->journal($r->id));
        $callback=DB::table('merchant_callback_outbox')->where('merchant_transaction_id',$r->merchant_transaction_id)->first();
        $this->assertSame('withdraw.failed',$callback->event);
        $this->assertSame('INSUFFICIENT_FUNDS',json_decode($callback->payload,true)['failure_code']);
        $this->assertSame(3,(int)DB::table('merchant_transactions')->where('id',$r->merchant_transaction_id)->value('status'));
        $this->assertSame('done',$executor->process($r->id));
        $this->assertSame(1,DB::table('merchant_callback_outbox')->count());
    }

    public function test_lost_rpc_reply_recovery_with_all_payout_switches_off_is_atomic(): void
    {
        $this->open(); $r=$this->submit(); [$g,$e,$executor]=$this->mocks();
        $hash=$this->signed($g);
        $g->shouldReceive('broadcastPayout')->once()->andReturnUsing(function () use ($r,$hash) {
            $this->assertSame(0,DB::transactionLevel());
            $this->assertSame('payout_unknown',$this->journal($r->id)->status);
            $this->assertSame($hash,$this->journal($r->id)->tx_hash);
            $this->assertNotNull($this->state($r->id)->broadcast_claimed_at);
            throw new \RuntimeException('simulated lost reply');
        });
        $e->shouldReceive('finalizedAccountingEvidence')->twice()->withArgs(fn($j)=>$j->tx_hash===$hash && $j->amount==='10')
            ->andReturn(null,$this->proof());
        $this->assertSame('retry',$executor->process($r->id));
        $this->assertSame('retry',$executor->process($r->id));
        $this->assertSame('payout_signed',$this->journal($r->id)->status);
        $this->assertNull(MerchantPayoutRequests::response($this->state($r->id))['txHash']);
        $this->assertSame('retry',$executor->process($r->id));
        config(['merchant_processing.payout_broadcast'=>true]);
        $this->assertSame('retry',$executor->process($r->id));
        config(['merchant_processing.payout_intake'=>false,'merchant_processing.payout_execution'=>false,'merchant_processing.payout_broadcast'=>false]);
        $this->assertSame('retry',$executor->process($r->id));
        $this->assertNotNull($this->journal($r->id)->active_sender);
        $this->assertSame('attached',DB::table('merchant_payout_reservations')->value('state'));
        $this->assertSame('done',$executor->process($r->id));
        $this->assertSame('confirmed',$this->state($r->id)->state);
        $this->assertSame('confirmed',$this->journal($r->id)->status);
        $this->assertNull($this->journal($r->id)->active_sender);
        $this->assertSame('confirmed',DB::table('merchant_payout_reservations')->value('state'));
        $this->assertNull($this->state($r->id)->signed_payload);
        $this->assertSame('10000000',DB::table('merchant_ledger_entries')->where('component','principal')->value('amount_units'));
        $this->assertSame('80',DB::table('merchant_ledger_entries')->where('component','gas')->value('amount_units'));
        $this->assertSame(2,(int)DB::table('merchant_transactions')->where('id',$r->merchant_transaction_id)->value('status'));
        $this->assertSame('withdraw.confirmed',DB::table('merchant_callback_outbox')->value('event'));
        $this->assertSame('done',$executor->process($r->id));
        $this->assertSame(1,DB::table('merchant_callback_outbox')->count());
        $this->assertSame(2,DB::table('merchant_ledger_entries')->count());
    }

    public function test_finalized_failure_debits_only_gas_and_releases_hold(): void
    {
        $this->open(); $r=$this->submit(); [$g,$e,$executor]=$this->mocks();
        $hash=$this->signed($g,'d');
        $g->shouldReceive('broadcastPayout')->once()->andReturn(['status'=>'submitted','hash'=>$hash]);
        $e->shouldReceive('finalizedAccountingEvidence')->once()->andReturn($this->proof('failed','20'));
        config(['merchant_processing.payout_broadcast'=>true]);
        for ($i=0;$i<3;++$i) $this->assertSame('retry',$executor->process($r->id));
        $this->assertSame('done',$executor->process($r->id));
        $this->assertSame('failed',$this->state($r->id)->state);
        $this->assertSame('failed',DB::table('merchant_payout_reservations')->value('state'));
        $this->assertSame(0,DB::table('merchant_ledger_entries')->where('component','principal')->count());
        $this->assertSame('20',DB::table('merchant_ledger_entries')->where('component','gas')->value('amount_units'));
        $this->assertSame('withdraw.failed',DB::table('merchant_callback_outbox')->value('event'));
    }

    public function test_callback_insert_failure_rolls_back_finality_ledger_and_hold(): void
    {
        $this->open(); $r=$this->submit(); [$g,$e,$executor]=$this->mocks();
        $hash=$this->signed($g,'e');
        $g->shouldReceive('broadcastPayout')->once()->andReturn(['status'=>'submitted','hash'=>$hash]);
        $e->shouldReceive('finalizedAccountingEvidence')->once()->andReturn($this->proof());
        config(['merchant_processing.payout_broadcast'=>true]);
        for ($i=0;$i<3;++$i) $this->assertSame('retry',$executor->process($r->id));
        // Database failure injected after ledger and hold updates via an outbox uniqueness conflict.
        DB::table('merchant_callback_outbox')->insert(['id'=>(string)Str::uuid(),'merchant_id'=>1,'merchant_transaction_id'=>$r->merchant_transaction_id,
            'event'=>'withdraw.confirmed','payload'=>'{}','status'=>'pending','attempts'=>0,'next_attempt_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        try { $executor->process($r->id); $this->fail('Expected outbox conflict.'); }
        catch (\Illuminate\Database\QueryException) { $this->assertTrue(true); }
        $this->assertSame('paying',$this->state($r->id)->state);
        $this->assertSame('payout_submitted',$this->journal($r->id)->status);
        $this->assertNotNull($this->journal($r->id)->active_sender);
        $this->assertSame('attached',DB::table('merchant_payout_reservations')->value('state'));
        $this->assertSame(0,DB::table('merchant_ledger_entries')->count());
        $this->assertSame(0,DB::table('merchant_ledger_outgoing_proofs')->count());
        $this->assertSame(6,(int)DB::table('merchant_transactions')->where('id',$r->merchant_transaction_id)->value('status'));
    }

    public function test_stale_signed_payload_never_broadcasts_and_keeps_hold(): void
    {
        $this->open(); $r=$this->submit(); [$g,$e,$executor]=$this->mocks();
        $this->signed($g,'f');
        $g->shouldNotReceive('broadcastPayout');
        $this->assertSame('retry',$executor->process($r->id));
        $this->assertSame('retry',$executor->process($r->id));
        DB::table('merchant_payout_requests')->where('id',$r->id)->update(['signed_at'=>now()->subMinutes(2)]);
        config(['merchant_processing.payout_broadcast'=>true]);
        $this->assertSame('retry',$executor->process($r->id));
        $this->assertSame('review',$this->state($r->id)->state);
        $this->assertNotNull($this->journal($r->id)->active_sender);
        $this->assertSame('attached',DB::table('merchant_payout_reservations')->value('state'));
        $this->assertNull($this->state($r->id)->broadcast_claimed_at);
    }

    public function test_provider_failure_never_marks_payout_failed_or_releases_funds(): void
    {
        $this->open(); $r=$this->submit();
        $q=\Mockery::mock(MerchantSweepQuoteProvider::class);
        $q->shouldReceive('quote')->once()->andThrow(new \RuntimeException('provider unavailable'));
        $this->app->instance(MerchantSweepQuoteProvider::class,$q);
        try { app(MerchantPayoutExecutor::class)->process($r->id); $this->fail('Expected provider exception.'); }
        catch (\RuntimeException $e) { $this->assertSame('provider unavailable',$e->getMessage()); }
        $this->assertSame('queued',$this->state($r->id)->state);
        $this->assertSame(0,DB::table('merchant_payout_reservations')->count());
        $this->assertSame(0,DB::table('merchant_callback_outbox')->count());
    }
}
