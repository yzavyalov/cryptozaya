<?php

namespace Tests\Feature;

use App\Services\Operations\Processing\MerchantProcessingTasks;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MerchantProcessingTasksTest extends TestCase
{
    private ?string $previousConnection = null;
    private MerchantProcessingTasks $tasks;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is required.');
        }

        $this->previousConnection = DB::getDefaultConnection();
        config([
            'database.connections.merchant_processing_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'merchant_processing.enabled' => true,
            'merchant_processing.credit_deposits' => false,
            'merchant_callbacks.enabled' => false,
            'merchant_callbacks.destinations' => [],
            'cache.default' => 'array',
        ]);
        DB::purge('merchant_processing_test');
        DB::setDefaultConnection('merchant_processing_test');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        Http::fake(['*' => Http::response([], 503)]);
        Http::preventStrayRequests();

        foreach ([
            '0001_01_01_000002_create_jobs_table.php',
            '2026_12_15_200000_create_outgoing_transfer_attempts_table.php',
            '2026_12_15_220000_add_merchant_source_to_outgoing_transfer_attempts.php',
            '2026_12_15_230000_create_incoming_transfer_events_table.php',
            '2026_12_16_000000_create_merchant_callback_outbox_table.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        Schema::create('merchant_wallets', function (Blueprint $t) {
            $t->id();
            $t->string('network');
            $t->string('number');
        });
        (require database_path('migrations/2026_12_26_160000_create_merchant_processing_tasks_table.php'))->up();
        $this->tasks = app(MerchantProcessingTasks::class);
    }

    protected function tearDown(): void
    {
        if ($this->previousConnection !== null) {
            DB::purge('merchant_processing_test');
            DB::setDefaultConnection($this->previousConnection);
        }
        parent::tearDown();
    }

    private function incoming(int $id, string $address, string $network = 'tron'): void
    {
        DB::table('incoming_transfer_events')->insert([
            'id' => $id, 'network' => $network, 'recipient' => $address, 'sender' => $address,
            'tx_hash' => hash('sha256', 'tx-'.$id), 'event_key' => 'native:0',
            'block_hash' => str_repeat('b', 64), 'block_number' => 100,
            'asset' => $network === 'tron' ? 'TRX' : 'ETH', 'token_address' => null,
            'amount_units' => '1000000', 'decimals' => $network === 'tron' ? 6 : 18,
            'payload_hash' => hash('sha256', 'payload-'.$id), 'status' => 'observed',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function task(): object
    {
        return DB::table('merchant_processing_tasks')->first();
    }

    private function seedIncoming(): void
    {
        $address = 'T'.str_repeat('a', 33);
        DB::table('merchant_wallets')->insert(['network' => 'tron', 'number' => $address]);
        $this->incoming(1, $address);
    }

    public function test_disabled_discovers_and_dispatches_nothing(): void
    {
        $this->seedIncoming();
        config(['merchant_processing.enabled' => false]);
        $this->assertSame(0, $this->tasks->discover(100));
        $this->assertSame(0, $this->tasks->dispatch(100));
        $this->assertSame(0, DB::table('merchant_processing_tasks')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_discovery_is_scoped_and_idempotent(): void
    {
        $this->seedIncoming();
        $this->incoming(2, 'T'.str_repeat('A', 33)); // Not the same TRON address.
        $this->incoming(3, 'T'.str_repeat('b', 33)); // Not a merchant wallet.
        $eth = '0x'.str_repeat('ab', 20);
        DB::table('merchant_wallets')->insert(['network' => 'ethereum', 'number' => '0x'.str_repeat('AB', 20)]);
        $this->incoming(4, $eth, 'ethereum');

        foreach (['merchant_api/submitted', 'manual/submitted', 'merchant_api/unknown'] as $fixture) {
            [$source, $status] = explode('/', $fixture);
            DB::table('outgoing_transfer_attempts')->insert([
                'id' => (string) Str::uuid(), 'source' => $source, 'wallet_type' => 'merchant_wallet',
                'merchant_id' => 1, 'wallet_id' => 1, 'network' => 'tron', 'asset' => 'TRX',
                'sender' => 'T'.str_repeat('a', 33), 'recipient' => 'T'.str_repeat('c', 33),
                'amount' => '1', 'status' => $status, 'request_hash' => hash('sha256', $fixture),
                'tx_hash' => hash('sha256', 'out-'.$fixture),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->assertSame(3, $this->tasks->discover(100));
        $this->assertSame(0, $this->tasks->discover(100));
        $this->assertSame(3, $this->tasks->dispatch(100));
        $this->assertSame(0, $this->tasks->dispatch(100));
        $this->assertSame(3, DB::table('jobs')->count());
        $this->assertSame(3, DB::table('merchant_processing_tasks')->where('state', 'queued')->count());
    }

    public function test_failed_enqueue_rolls_back_task_claim(): void
    {
        $this->seedIncoming();
        $this->tasks->discover(100);
        Schema::drop('jobs');
        try {
            $this->tasks->dispatch(100);
            $this->fail('Expected database queue failure.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame('ready', $this->task()->state);
            $this->assertNull($this->task()->lease_token);
        }
    }

    public function test_expired_claim_is_recovered_and_stale_job_cannot_run(): void
    {
        $this->seedIncoming();
        $this->tasks->discover(100);
        $this->tasks->dispatch(100);
        $old = $this->task();
        DB::table('merchant_processing_tasks')->where('id', $old->id)->update([
            'state' => 'running', 'lease_until' => now()->subSecond(),
        ]);
        $this->assertSame(1, $this->tasks->dispatch(100));
        $new = $this->task();
        $this->assertNotSame($old->lease_token, $new->lease_token);
        $this->tasks->run($old->id, $old->lease_token);
        $this->assertSame('queued', $this->task()->state);
        DB::table('incoming_transfer_events')->where('id', 1)->update(['status' => 'verified']);
        $this->tasks->run($new->id, $new->lease_token);
        $this->assertSame('done', $this->task()->state);
        $this->tasks->run($new->id, $new->lease_token);
        $this->assertSame(1, (int) $this->task()->attempts);
        Http::assertNothingSent();
    }

    public function test_provider_failure_retries_without_credit_or_broadcast(): void
    {
        $this->seedIncoming();
        $this->tasks->discover(100);
        $this->tasks->dispatch(100);
        $task = $this->task();
        $this->tasks->run($task->id, $task->lease_token);
        $this->assertSame('retry', $this->task()->state);
        $this->assertNotNull($this->task()->next_attempt_at);
        $this->assertSame('observed', DB::table('incoming_transfer_events')->where('id', 1)->value('status'));
        $this->assertSame(0, $this->tasks->dispatch(100));
        DB::table('merchant_processing_tasks')->where('id', $task->id)->update(['next_attempt_at' => now()->subSecond()]);
        $this->assertSame(1, $this->tasks->dispatch(100));
    }

    public function test_expired_final_callback_attempt_becomes_review_without_http(): void
    {
        config(['merchant_callbacks.enabled' => true]);
        $id = (string) Str::uuid();
        DB::table('merchant_callback_outbox')->insert([
            'id' => $id, 'merchant_id' => 1, 'merchant_transaction_id' => 1,
            'event' => 'withdraw.confirmed', 'payload' => '{}', 'status' => 'sending',
            'attempts' => 10, 'lease_until' => now()->subSecond(), 'lease_token' => (string) Str::uuid(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(1, $this->tasks->discover(100));
        $this->assertSame(1, $this->tasks->dispatch(100));
        $task = $this->task();
        $this->tasks->run($task->id, $task->lease_token);
        $this->assertSame('review', $this->task()->state);
        $this->assertSame('dead', DB::table('merchant_callback_outbox')->where('id', $id)->value('status'));
        Http::assertNothingSent();
    }

    public function test_150_observations_can_be_registered_without_duplicate_jobs(): void
    {
        $address = 'T'.str_repeat('a', 33);
        DB::table('merchant_wallets')->insert(['network' => 'tron', 'number' => $address]);
        for ($i = 1; $i <= 150; ++$i) {
            $this->incoming($i, $address);
        }
        $this->assertSame(150, $this->tasks->discover(200));
        $this->assertSame(150, $this->tasks->dispatch(1000));
        $this->assertSame(0, $this->tasks->discover(200));
        $this->assertSame(0, $this->tasks->dispatch(1000));
        $this->assertSame(150, DB::table('jobs')->count());
        Http::assertNothingSent();
    }
}
