<?php

namespace Tests\Feature;

use App\Services\Operations\MerchantDepositProcessor;
use App\Services\Operations\Processing\MerchantProcessingTasks;
use App\Services\Operations\Processing\MerchantProcessingSources;
use App\Services\Operations\Sweep\MerchantSweepPlanner;
use App\Services\Operations\Sweep\MerchantSweepQuoter;
use App\Services\Operations\Sweep\MerchantSweepQuoteProvider;
use App\Services\Operations\Sweep\ExactUnits;
use Illuminate\Support\Facades\Queue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class MerchantSweepPlanningTest extends TestCase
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
            'database.connections.merchant_sweep_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'merchant_processing.enabled' => true,
            'merchant_processing.credit_deposits' => true,
            'merchant_processing.sweep_planning' => true,
            'merchant_processing.sweep_first_credit_id' => '1',
            'merchant_callbacks.enabled' => false,
            'cache.default' => 'array',
        ]);
        DB::purge('merchant_sweep_test');
        DB::setDefaultConnection('merchant_sweep_test');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        Http::fake();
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
            '2026_12_27_100000_create_merchant_sweep_plans.php',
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
        $this->processor = app(MerchantDepositProcessor::class);
    }

    protected function tearDown(): void
    {
        if ($this->previous !== null) {
            DB::purge('merchant_sweep_test');
            DB::setDefaultConnection($this->previous);
        }
        parent::tearDown();
    }

    private function event(int $id, string $units, array $changes = []): void
    {
        DB::table('incoming_transfer_events')->insert(array_replace([
            'id' => $id, 'network' => 'ethereum', 'recipient' => $this->address, 'sender' => $this->sender,
            'tx_hash' => hash('sha256', 'tx-'.$id), 'event_key' => 'log:0', 'block_hash' => str_repeat('c',64),
            'block_number' => 101, 'asset' => 'USDT', 'token_address' => '0x'.str_repeat('3',40),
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

    private function planner(): MerchantSweepPlanner
    {
        return app(MerchantSweepPlanner::class);
    }

    private function batch(): object
    {
        return DB::table('merchant_sweep_batches')->first();
    }

    private function mockQuote(array $responses): MerchantSweepQuoter
    {
        $provider = \Mockery::mock(MerchantSweepQuoteProvider::class);
        $expectation = $provider->shouldReceive('quote')->times(count($responses));
        $expectation->andReturn(...$responses);
        return new MerchantSweepQuoter($provider);
    }

    public function test_exact_reservation_of_partial_and_overpaid_receipts_is_idempotent(): void
    {
        $a = $this->receipt(1, '60000000');
        $b = $this->receipt(2, '40000000');
        $c = $this->receipt(3, '5000000');
        $this->assertSame('done', $this->planner()->plan($a));
        $this->assertSame('done', $this->planner()->plan($b));
        $this->assertSame('done', $this->planner()->plan($c));
        $this->assertSame('105000000', $this->batch()->principal_units);
        $this->assertSame(3, (int) $this->batch()->receipt_count);
        $this->assertSame(1, DB::table('merchant_sweep_batches')->count());
        $this->assertSame(3, DB::table('merchant_sweep_receipts')->count());
        $later = $this->receipt(4, '1000000');
        $this->assertSame('retry', $this->planner()->plan($later));
        $this->assertSame('105000000', $this->batch()->principal_units);
        $this->assertSame(0, DB::table('outgoing_transfer_attempts')->count());
        Http::assertNothingSent();
    }

    public function test_opt_in_and_explicit_floor_are_required(): void
    {
        $id = $this->receipt(1, '100000000');
        config(['merchant_processing.sweep_planning' => false]);
        $this->assertSame('retry', $this->planner()->plan($id));
        $this->assertSame([], app(MerchantProcessingSources::class)->undiscovered(MerchantProcessingSources::SWEEP_PLAN, 'ethereum', 20));
        config(['merchant_processing.sweep_planning' => true, 'merchant_processing.sweep_first_credit_id' => null]);
        $this->assertSame('retry', $this->planner()->plan($id));
        $this->assertSame(0, DB::table('merchant_sweep_batches')->count());
    }

    public function test_historical_unreserved_receipt_prevents_collection(): void
    {
        $a = $this->receipt(1, '60000000');
        $b = $this->receipt(2, '40000000');
        config(['merchant_processing.sweep_first_credit_id' => (string) $b]);
        $this->assertSame('review', $this->planner()->plan($a));
        $this->assertSame('review', $this->planner()->plan($b));
        $this->assertSame(0, DB::table('merchant_sweep_receipts')->count());
    }

    public function test_other_merchant_main_and_duplicate_main_are_not_used(): void
    {
        $id = $this->receipt(1, '100000000');
        DB::table('merchant_wallets')->where('id', 2)->update(['merchant_id'=>2]);
        $this->assertSame('retry', $this->planner()->plan($id));
        DB::table('merchant_wallets')->where('id', 2)->update(['merchant_id'=>1]);
        DB::table('merchant_wallets')->insert([
            'id'=>3, 'merchant_id'=>1, 'status'=>3, 'network'=>'ethereum', 'number'=>'0x'.str_repeat('5',40),
        ]);
        $this->assertSame('review', $this->planner()->plan($id));
        $this->assertSame(0, DB::table('merchant_sweep_batches')->count());
    }

    public function test_internal_funding_cannot_be_a_customer_receipt(): void
    {
        $this->event(1, '100000000', ['sender'=>'0x'.str_repeat('4',40)]);
        $this->assertSame('review', $this->processor->process(1));
        $this->assertSame(0, DB::table('incoming_transfer_credits')->count());
    }

    public function test_token_fee_deficit_and_main_funding_quote(): void
    {
        $this->assertSame('done', $this->planner()->plan($this->receipt(1, '100000000')));
        $quote = $this->mockQuote([
            ['asset'=>'USDT','native'=>'ETH','amount_units'=>'100000000','asset_units'=>'100000000','native_units'=>'10','fee_units'=>'100'],
            ['asset'=>'ETH','native'=>'ETH','amount_units'=>'90','asset_units'=>'200','native_units'=>'200','fee_units'=>'20'],
        ]);
        $this->assertSame('done', $quote->quote($this->batch()->id));
        $batch = $this->batch();
        $this->assertSame('ready_for_funding', $batch->state);
        $this->assertSame('90', $batch->funding_units);
        $this->assertSame('20', $batch->funding_fee_units);
        $this->assertNotNull($batch->quote_expires_at);
        $this->assertSame('done', $quote->quote($batch->id));
        $this->assertSame(0, DB::table('outgoing_transfer_attempts')->count());
    }

    public function test_native_principal_is_preserved_and_when_main_insufficient_retries(): void
    {
        DB::table('currencies')->update(['name'=>'ETH']);
        DB::table('merchant_transactions')->update(['sum'=>'0.0000000000000001']);
        $id = $this->receipt(1, '100', ['asset'=>'ETH','decimals'=>18,'event_key'=>'native','token_address'=>null]);
        $this->assertSame('done', $this->planner()->plan($id));
        $quote = $this->mockQuote([
            ['asset'=>'ETH','native'=>'ETH','amount_units'=>'100','asset_units'=>'100','native_units'=>'100','fee_units'=>'20'],
            ['asset'=>'ETH','native'=>'ETH','amount_units'=>'20','asset_units'=>'24','native_units'=>'24','fee_units'=>'5'],
        ]);
        $this->assertSame('retry', $quote->quote($this->batch()->id));
        $this->assertSame('waiting_main_funds', $this->batch()->state);
        $this->assertSame('20', $this->batch()->funding_units);
        $this->assertSame('100', $this->batch()->principal_units);
    }

    public function test_missing_principal_requires_review_and_provider_failure_retries(): void
    {
        $this->assertSame('done', $this->planner()->plan($this->receipt(1, '100000000')));
        $provider = \Mockery::mock(MerchantSweepQuoteProvider::class);
        $provider->shouldReceive('quote')->once()->andThrow(new \RuntimeException('provider failure'));
        $this->assertSame('retry', (new MerchantSweepQuoter($provider))->quote($this->batch()->id));
        $this->assertSame('quote_retry', $this->batch()->state);
        $this->assertNull($this->batch()->quoted_at);
        $quote = $this->mockQuote([
            ['asset'=>'USDT','native'=>'ETH','amount_units'=>'100000000','asset_units'=>'99999999','native_units'=>'100','fee_units'=>'20'],
        ]);
        $this->assertSame('review', $quote->quote($this->batch()->id));
        $this->assertSame('principal_not_present', $this->batch()->last_result);
        $this->assertSame(1, (int) $this->batch()->active_wallet_id);
        Http::assertNothingSent();
    }

    public function test_already_funded_source_requires_no_funding_quote(): void
    {
        $this->assertSame('done', $this->planner()->plan($this->receipt(1, '100000000')));
        $quote = $this->mockQuote([
            ['asset'=>'USDT','native'=>'ETH','amount_units'=>'100000000','asset_units'=>'100000000','native_units'=>'100','fee_units'=>'100'],
        ]);
        $this->assertSame('done', $quote->quote($this->batch()->id));
        $this->assertSame('ready_for_sweep', $this->batch()->state);
        $this->assertSame('0', $this->batch()->funding_units);
        $this->assertNull($this->batch()->funding_fee_units);
    }

    public function test_queue_discovery_is_durable_and_nonduplicating(): void
    {
        $this->receipt(1, '100000000');
        $tasks = app(MerchantProcessingTasks::class);
        $this->assertSame(1, $tasks->discover(200));
        $this->assertSame(0, $tasks->discover(200));
        Queue::fake();
        $this->assertSame(1, $tasks->dispatch(300));
        $row = DB::table('merchant_processing_tasks')->first();
        $this->assertSame('merchant-sweep-plan-ethereum', $row->queue);
        $tasks->run((int) $row->id, $row->lease_token);
        $this->assertSame('done', DB::table('merchant_processing_tasks')->where('id',$row->id)->value('state'));
        $this->assertSame(1, $tasks->discover(200));
        $this->assertSame(0, $tasks->discover(200));
        $this->assertSame(1, DB::table('merchant_processing_tasks')->where('queue','merchant-sweep-quote-ethereum')->count());
        Http::assertNothingSent();
    }

    public function test_tron_token_funding_quote_uses_sun_and_preserves_usdt(): void
    {
        $this->address = 'TBXSw8fM4jpQkGc6zZjsVABFpVN7UvXPdV';
        $this->sender = 'TD5gsCwxykWsLN9aPrq2TAfNjByuZKYp4E';
        DB::table('merchant_wallets')->where('id',1)->update(['network'=>'tron','number'=>$this->address]);
        DB::table('merchant_wallets')->where('id',2)->update(['network'=>'tron','number'=>'TLjCNWCDT5eP5de14tco1WgHs66BNqDLVQ']);
        DB::table('merchant_transactions')->update(['network'=>'tron','wallet_to'=>$this->address]);
        DB::table('currencies')->update(['network'=>'tron','name'=>'USDT (trc20)']);
        DB::table('crypto_scan_boundaries')->insert(['network'=>'tron','first_credit_block'=>100]);
        $id = $this->receipt(1, '100000000', ['network'=>'tron','token_address'=>'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t']);
        $this->assertSame('done', $this->planner()->plan($id));
        $quote = $this->mockQuote([
            ['asset'=>'USDT','native'=>'TRX','amount_units'=>'100000000','asset_units'=>'100000000','native_units'=>'0','fee_units'=>'12000000'],
            ['asset'=>'TRX','native'=>'TRX','amount_units'=>'12000000','asset_units'=>'15000000','native_units'=>'15000000','fee_units'=>'1000000'],
        ]);
        $this->assertSame('done', $quote->quote($this->batch()->id));
        $this->assertSame('ready_for_funding', $this->batch()->state);
        $this->assertSame('12000000', $this->batch()->funding_units);
        $this->assertSame('100000000', $this->batch()->principal_units);
    }

    public function test_integer_arithmetic_does_not_round_large_amounts(): void
    {
        $this->assertSame('1000000000000000000000000000000', ExactUnits::add('999999999999999999999999999999', '1'));
        $this->assertSame('999999999999999999999999999999', ExactUnits::deficit('1000000000000000000000000000000', '1'));
        $this->assertSame('0', ExactUnits::deficit('100', '101'));
    }
}
