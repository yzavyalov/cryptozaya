<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\OperationController;
use App\Models\Merchant;
use App\Services\Operations\IncomingCreditService;
use App\Services\Operations\MerchantDepositProcessor;
use App\Services\Operations\MerchantDepositProgress;
use App\Services\Operations\Processing\MerchantProcessingTasks;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class MerchantDepositProcessorTest extends TestCase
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
            'database.connections.merchant_deposit_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'merchant_processing.enabled' => true,
            'merchant_processing.credit_deposits' => true,
            'merchant_callbacks.enabled' => false,
            'cache.default' => 'array',
        ]);
        DB::purge('merchant_deposit_test');
        DB::setDefaultConnection('merchant_deposit_test');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        Http::fake();
        Http::preventStrayRequests();

        Schema::create('users', fn (Blueprint $t) => $t->id());
        Schema::create('merchants', function (Blueprint $t) {
            $t->id(); $t->integer('status')->default(2); $t->string('token')->nullable();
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
        ] as $migration) (require database_path('migrations/'.$migration))->up();

        DB::table('merchants')->insert([['id'=>1,'token'=>hash('sha256','deposit-test-1')], ['id'=>2,'token'=>hash('sha256','deposit-test-2')]]);
        DB::table('currencies')->insert(['id' => 1, 'name' => 'USDT (erc20)', 'network' => 'ethereum']);
        DB::table('merchant_wallets')->insert([
            'id' => 1, 'merchant_id' => 1, 'network' => 'ethereum', 'number' => $this->address,
            'status' => 1, 'merchant_transaction_id' => 'order-1', 'merchant_user_id' => '17',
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
            DB::purge('merchant_deposit_test');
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

    private function progress(): array
    {
        return MerchantDepositProgress::response(MerchantDepositProgress::units(
            DB::table('merchant_transactions')->where('id', 1)->first(), 'USDT',
            DB::table('merchant_deposit_requests')->where('merchant_transaction_id',1)->value('expires_at')
        ));
    }

    public function test_partial_exact_overpayment_and_replay(): void
    {
        $this->event(1, '60000000');
        $this->event(2, '40000000');
        $this->event(3, '5000000');
        $this->assertSame('credited', $this->processor->process(1));
        $this->assertSame('partially_paid', $this->progress()['payment_status']);
        $this->assertSame('60', $this->progress()['received_amount']);
        $this->assertSame(1, (int) DB::table('merchant_transactions')->value('status'));
        $this->assertSame('credited', $this->processor->process(2));
        $this->assertSame('paid', $this->progress()['payment_status']);
        $this->assertSame(2, (int) DB::table('merchant_transactions')->value('status'));
        $this->assertSame('credited', $this->processor->process(3));
        $this->assertSame('already_credited', $this->processor->process(3));
        $this->assertSame('105', $this->progress()['received_amount']);
        $this->assertSame('100', $this->progress()['requested_amount']);
        $this->assertSame('overpaid', $this->progress()['payment_status']);
        $this->assertSame(3, DB::table('incoming_transfer_credits')->count());
        $this->assertSame(3, DB::table('merchant_callback_outbox')->where('event','deposit.received')->count());
        $this->assertSame(1, DB::table('merchant_callback_outbox')->where('event','deposit.confirmed')->count());
        $payload = json_decode(DB::table('merchant_callback_outbox')->where('event','deposit.confirmed')->value('payload'),true);
        $this->assertSame('100', $payload['received_amount']);
        $this->assertSame('40', $payload['receipt_amount']);
        Http::assertNothingSent();
    }

    public function test_boundary_is_read_before_credit_lookup_and_replay_stays_safe(): void
    {
        $this->event(1, '100000000');
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->assertSame('credited', $this->processor->process(1));
            $queries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $index = function (string $table) use ($queries): int {
            foreach ($queries as $i => $sql) {
                if (str_contains($sql, $table)) return $i;
            }
            $this->fail('Missing query: '.$table);
        };
        $this->assertLessThan($index('incoming_transfer_credits'), $index('crypto_scan_boundaries'));
        DB::table('crypto_scan_boundaries')->where('network','ethereum')->delete();
        $this->assertSame('already_credited', $this->processor->process(1));
        $this->event(2, '1000000');
        $this->assertSame('retry', $this->processor->process(2));
        $this->assertSame(1, DB::table('incoming_transfer_credits')->count());
        $this->assertSame(2, DB::table('merchant_callback_outbox')->count());
        Http::assertNothingSent();
    }

    public function test_late_observation_is_credited_to_original_order(): void
    {
        DB::table('merchant_deposit_requests')->update(['expires_at' => now()->subMinutes(5)]);
        $this->assertSame('expired', $this->progress()['payment_status']);
        $this->event(1, '100000000');
        $this->assertSame('credited', $this->processor->process(1));
        $this->assertSame('paid', $this->progress()['payment_status']);
        $this->assertSame(1, $this->progress()['late_observed_count']);
        $payload = json_decode(DB::table('merchant_callback_outbox')->where('event','deposit.received')->value('payload'),true);
        $this->assertTrue($payload['observed_after_expiry']);
    }

    public function test_wrong_asset_unverified_historical_and_missing_boundary_refused(): void
    {
        $this->event(1, '100000000', ['asset' => 'USDC']);
        $this->event(2, '100000000', ['status' => 'observed']);
        $this->event(3, '100000000', ['block_number' => 99]);
        $this->assertSame('review', $this->processor->process(1));
        $this->assertSame('retry', $this->processor->process(2));
        $this->assertSame('review', $this->processor->process(3));
        DB::table('crypto_scan_boundaries')->delete();
        $this->event(4, '100000000');
        $this->assertSame('retry', $this->processor->process(4));
        $this->assertSame(0, DB::table('incoming_transfer_credits')->count());
        $this->assertSame(0, DB::table('merchant_callback_outbox')->count());
    }

    public function test_ambiguous_address_and_internal_payment_refused(): void
    {
        $this->event(1, '100000000');
        DB::table('wallets')->insert(['network' => 'ethereum','number' => $this->address]);
        $this->assertSame('review', $this->processor->process(1));
        DB::table('wallets')->delete();
        DB::table('merchant_wallets')->insert(['merchant_id'=>1,'network'=>'ethereum','number'=>$this->sender,'status'=>3]);
        $this->assertSame('review', $this->processor->process(1));
        $this->assertSame(0, DB::table('incoming_transfer_credits')->count());
    }

    public function test_queue_is_opt_in_and_credit_job_is_replay_safe(): void
    {
        $this->event(1, '100000000');
        $tasks = app(MerchantProcessingTasks::class);
        config(['merchant_processing.credit_deposits' => false]);
        $this->assertSame(0, $tasks->discover(100));
        config(['merchant_processing.credit_deposits' => true]);
        $this->assertSame(1, $tasks->discover(100));
        $this->assertSame(1, $tasks->dispatch(100));
        $task = DB::table('merchant_processing_tasks')->first();
        $this->assertSame('merchant-credit-ethereum', $task->queue);
        $tasks->run($task->id,$task->lease_token);
        $tasks->run($task->id,$task->lease_token);
        $this->assertSame(1, DB::table('incoming_transfer_credits')->count());
        $this->assertSame('done', DB::table('merchant_processing_tasks')->value('state'));
        $this->assertSame(0, $tasks->discover(100));
        Http::assertNothingSent();
    }

    public function test_manual_and_automatic_path_share_same_credit_identity(): void
    {
        $this->event(1, '40000000');
        $this->assertSame('review', $this->processor->process(1, 2));
        $this->assertSame('credited', app(IncomingCreditService::class)->credit(1,1));
        $this->assertSame('already_credited', $this->processor->process(1));
        $this->assertSame(1, DB::table('incoming_transfer_credits')->count());
    }

    public function test_api_status_is_scoped_and_exposes_actual_amount(): void
    {
        $this->event(1, '95000000');
        $this->processor->process(1);
        $request = Request::create('/api/deposits/1','GET');
        $request->attributes->set('merchant',Merchant::findOrFail(1));
        $response = app(OperationController::class)->depositStatus($request,'1');
        $this->assertSame(200,$response->getStatusCode());
        $this->assertSame('95',$response->getData(true)['received_amount']);
        $this->assertSame('partially_paid',$response->getData(true)['payment_status']);
        $request->attributes->set('merchant',Merchant::findOrFail(2));
        $this->assertSame(404,app(OperationController::class)->depositStatus($request,'1')->getStatusCode());
        $request->attributes->set('merchant',Merchant::findOrFail(1));
        DB::table('merchants')->where('id',1)->update(['token'=>hash('sha256','rotated-token')]);
        $this->assertSame(403,app(OperationController::class)->depositStatus($request,'1')->getStatusCode());
        $request->attributes->set('merchant',Merchant::findOrFail(1));
        $this->assertSame(200,app(OperationController::class)->depositStatus($request,'1')->getStatusCode());
    }
    public function test_tron_overpayment_and_case_sensitive_address(): void
    {
        $address='TBXSw8fM4jpQkGc6zZjsVABFpVN7UvXPdV';
        $sender='TD5gsCwxykWsLN9aPrq2TAfNjByuZKYp4E';
        DB::table('merchant_wallets')->update(['network'=>'tron','number'=>$address]);
        DB::table('merchant_transactions')->update(['network'=>'tron','wallet_to'=>$address]);
        DB::table('currencies')->update(['network'=>'tron','name'=>'USDT (trc20)']);
        DB::table('crypto_scan_boundaries')->insert(['network'=>'tron','first_credit_block'=>100]);
        $this->event(1,'105000000',['network'=>'tron','recipient'=>$address,'sender'=>$sender]);
        $this->event(2,'1000000',['network'=>'tron','recipient'=>strtolower($address),'sender'=>$sender]);
        $this->assertSame('review',$this->processor->process(2));
        $this->assertSame('credited',$this->processor->process(1));
        $this->assertSame('overpaid',$this->progress()['payment_status']);
        $this->assertSame('105',$this->progress()['received_amount']);
    }

    public function test_outbox_failure_rolls_back_credit_and_event(): void
    {
        $this->event(1,'100000000');
        DB::table('merchant_callback_outbox')->insert([
            'id'=>(string)\Illuminate\Support\Str::uuid(),'merchant_id'=>1,'merchant_transaction_id'=>1,
            'event'=>'deposit.confirmed','payload'=>'{}','status'=>'pending','attempts'=>0,'created_at'=>now(),'updated_at'=>now(),
        ]);
        try {
            $this->processor->process(1);
            $this->fail('Expected unique callback conflict.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame(0,DB::table('incoming_transfer_credits')->count());
            $this->assertSame('verified',DB::table('incoming_transfer_events')->value('status'));
            $this->assertSame(1,(int)DB::table('merchant_transactions')->value('status'));
            $this->assertSame(1,DB::table('merchant_callback_outbox')->count());
        }
    }

}
