<?php

namespace Tests\Feature;

use App\Services\Operations\MerchantDepositProcessor;
use App\Services\Operations\Processing\MerchantProcessingTasks;
use App\Services\Operations\Processing\MerchantProcessingSources;
use App\Services\Operations\Sweep\MerchantSweepPlanner;
use App\Services\Operations\Sweep\MerchantSweepQuoter;
use App\Services\Operations\Sweep\MerchantSweepQuoteProvider;
use App\Services\Operations\Sweep\MerchantSweepExecutor;
use App\Services\Operations\Sweep\MerchantSweepGateway;
use App\Services\Operations\OutgoingReconciliationService;
use App\Services\Operations\TransferEvidence;
use App\Services\Ethereum\EthereumService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class MerchantSweepExecutionTest extends TestCase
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
            'database.connections.merchant_sweep_exec_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'merchant_processing.enabled' => true,
            'merchant_processing.credit_deposits' => true,
            'merchant_processing.sweep_planning' => true,
            'merchant_processing.sweep_execution' => true,
            'merchant_processing.sweep_broadcast' => false,
            'app.key' => 'base64:'.base64_encode(str_repeat('T',32)),
            'services.ethereum.tokens.usdt' => '0xdac17f958d2ee523a2206206994597c13d831ec7',
            'merchant_processing.sweep_first_credit_id' => '1',
            'merchant_callbacks.enabled' => false,
            'cache.default' => 'array',
        ]);
        DB::purge('merchant_sweep_exec_test');
        DB::setDefaultConnection('merchant_sweep_exec_test');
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
            DB::purge('merchant_sweep_exec_test');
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

    private function ready(bool $fund = false): string
    {
        $this->assertSame('done', $this->planner()->plan($this->receipt(1,'100000000')));
        $quotes = [['asset'=>'USDT','native'=>'ETH','amount_units'=>'100000000','asset_units'=>'100000000','native_units'=>$fund?'10':'100','fee_units'=>'100']];
        if ($fund) $quotes[] = ['asset'=>'ETH','native'=>'ETH','amount_units'=>'90','asset_units'=>'200','native_units'=>'200','fee_units'=>'20'];
        $this->assertSame('done',$this->mockQuote($quotes)->quote($this->batch()->id));
        return $this->batch()->id;
    }

    private function outbound(): object
    {
        return DB::table('outgoing_transfer_attempts')->first();
    }

    private function transfer(): object
    {
        return DB::table('merchant_sweep_transfers')->first();
    }

    private function gateway()
    {
        return \Mockery::mock(MerchantSweepGateway::class);
    }

    private function executor($gateway, ?MerchantSweepQuoter $quoter=null, ?OutgoingReconciliationService $evidence=null): MerchantSweepExecutor
    {
        return new MerchantSweepExecutor($gateway,$quoter??app(MerchantSweepQuoter::class),$evidence??app(OutgoingReconciliationService::class));
    }

    private function mockSign($gateway, string $hash, string $asset='USDT', string $amount='100', string $fee='100'): void
    {
        $unsigned='0x02abcd';
        $signature='0x'.str_repeat('a',130);
        $gateway->shouldReceive('sign')->once()->withArgs(function($intent,$key)use($asset,$amount,$fee){
            return $intent['asset']===$asset && $intent['amount']===$amount && $intent['maxFeeUnits']===$fee
                && $key==='fake-encrypted-wallet';
        })->andReturn(compact('unsigned','signature','hash'));
        $gateway->shouldReceive('verify')->once()->andReturn(['verified'=>true,'hash'=>$hash]);
    }

    private function proof(object $row, array $changes=[]): array
    {
        $units = $row->asset==='ETH' ? '90' : '100000000';
        $contract = config('services.ethereum.tokens.usdt');
        $to = substr($row->recipient,2);
        $from = substr($row->sender,2);
        $amount = str_pad(TransferEvidence::decimalHex($units),64,'0',STR_PAD_LEFT);
        return array_replace([
            'found'=>true,'hash'=>$row->tx_hash,'chain_id'=>'1','from'=>$row->sender,
            'to'=>$row->asset==='ETH'?$row->recipient:$contract,
            'value_wei'=>$row->asset==='ETH'?$units:'0',
            'input'=>$row->asset==='ETH'?'0x':'0xa9059cbb'.str_pad($to,64,'0',STR_PAD_LEFT).$amount,
            'logs'=>$row->asset==='ETH'?[]:[['address'=>$contract,'topics'=>[
                '0x'.TransferEvidence::TOPIC,'0x'.str_pad($from,64,'0',STR_PAD_LEFT),'0x'.str_pad($to,64,'0',STR_PAD_LEFT)],
                'data'=>'0x'.$amount]],
            'block_number'=>200,'confirmations'=>80,'finalized'=>true,'status'=>'confirmed',
        ],$changes);
    }

    public function test_execution_disabled_and_broadcast_disabled_independently(): void
    {
        $id=$this->ready();
        $gateway=$this->gateway();
        $gateway->shouldNotReceive('broadcast');
        $hash='0x'.str_repeat('a',64);
        $this->mockSign($gateway,$hash);
        $executor=$this->executor($gateway);
        config(['merchant_processing.sweep_execution'=>false]);
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
        config(['merchant_processing.sweep_execution'=>true]);
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame(MerchantSweepExecutor::SIGNING,$this->outbound()->status);
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame(MerchantSweepExecutor::SIGNED,$this->outbound()->status);
        $this->assertSame($hash,$this->outbound()->tx_hash);
        $this->assertStringNotContainsString('0x02abcd',$this->transfer()->signed_payload);
        $this->assertSame('0x02abcd',json_decode(Crypt::decryptString($this->transfer()->signed_payload),true)['unsigned']);
        $this->assertSame('retry',$executor->process($id));
        $this->assertNull($this->transfer()->broadcast_claimed_at);
        $this->assertNotNull($this->outbound()->active_sender);
    }

    public function test_lost_rpc_reply_never_rebroadcasts_and_only_finalized_exact_proof_collects(): void
    {
        $id=$this->ready();
        config(['merchant_processing.sweep_broadcast'=>true]);
        $gateway=$this->gateway();
        $hash='0x'.str_repeat('a',64);
        $this->mockSign($gateway,$hash);
        $gateway->shouldReceive('broadcast')->once()->andReturnUsing(function($intent,$unsigned,$signature,$expectedHash)use($hash){
            $this->assertSame(0,DB::transactionLevel());
            $this->assertSame($hash,$expectedHash);
            $this->assertSame($hash,$this->outbound()->tx_hash);
            $this->assertSame(MerchantSweepExecutor::UNKNOWN,$this->outbound()->status);
            $this->assertNotNull($this->transfer()->broadcast_claimed_at);
            $this->assertNotNull($this->transfer()->signed_payload);
            throw new \RuntimeException('simulated RPC timeout');
        });
        $executor=$this->executor($gateway);
        $executor->process($id);
        $executor->process($id);
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame(MerchantSweepExecutor::UNKNOWN,$this->outbound()->status);
        $row=$this->outbound();
        $mock=$this->mock(EthereumService::class);
        $mock->shouldReceive('getTransactionInfo')->times(4)->with($hash)->andReturn(
            ['found'=>false],$this->proof($row,['finalized'=>false]),$this->proof($row,['input'=>'0x']),$this->proof($row));
        for($i=0;$i<3;$i++) {
            $this->assertSame('retry',$executor->process($id));
            $this->assertNotNull($this->outbound()->active_sender);
            $this->assertNotNull($this->batch()->active_wallet_id);
        }
        $this->assertSame('done',$executor->process($id));
        $this->assertSame('confirmed',$this->outbound()->status);
        $this->assertSame('collected',$this->batch()->state);
        $this->assertNull($this->batch()->active_wallet_id);
        $this->assertNull($this->outbound()->active_sender);
        $this->assertNull($this->transfer()->signed_payload);
        $this->assertNotNull($this->transfer()->finalized_at);
        $this->assertSame('done',$executor->process($id));
        $this->assertSame(1,DB::table('outgoing_transfer_attempts')->count());
    }

    public function test_existing_broadcast_claim_after_crash_is_reconciled_without_new_send(): void
    {
        $id=$this->ready();
        config(['merchant_processing.sweep_broadcast'=>true]);
        $gateway=$this->gateway();
        $hash='0x'.str_repeat('a',64);
        $this->mockSign($gateway,$hash);
        $gateway->shouldNotReceive('broadcast');
        $executor=$this->executor($gateway);
        $executor->process($id);
        $executor->process($id);
        DB::table('outgoing_transfer_attempts')->update(['status'=>MerchantSweepExecutor::UNKNOWN]);
        DB::table('merchant_sweep_transfers')->update(['broadcast_claimed_at'=>now()]);
        $this->mock(EthereumService::class)->shouldReceive('getTransactionInfo')->once()->with($hash)->andReturn(['found'=>false]);
        $this->assertSame('retry',$executor->process($id));
        $this->assertNotNull($this->outbound()->active_sender);
        $this->assertSame(MerchantSweepExecutor::UNKNOWN,$this->outbound()->status);
    }

    public function test_finalized_failure_does_not_release_deposit_reservation(): void
    {
        $id=$this->ready();
        config(['merchant_processing.sweep_broadcast'=>true]);
        $gateway=$this->gateway();
        $hash='0x'.str_repeat('a',64);
        $this->mockSign($gateway,$hash);
        $gateway->shouldReceive('broadcast')->once()->andReturn(['hash'=>$hash,'status'=>'submitted']);
        $executor=$this->executor($gateway);
        $executor->process($id);
        $executor->process($id);
        $executor->process($id);
        $this->assertSame(MerchantSweepExecutor::SUBMITTED,$this->outbound()->status);
        $this->mock(EthereumService::class)->shouldReceive('getTransactionInfo')->once()
            ->andReturn($this->proof($this->outbound(),['status'=>'failed','logs'=>[]]));
        $this->assertSame('review',$executor->process($id));
        $this->assertSame('failed',$this->outbound()->status);
        $this->assertNull($this->outbound()->active_sender);
        $this->assertNotNull($this->batch()->active_wallet_id);
        $this->assertSame('review',$this->batch()->state);
        $this->assertSame('review',$executor->process($id));
    }

    public function test_funding_finalizes_before_sweep_and_preserves_receipt_principal(): void
    {
        $id=$this->ready(true);
        config(['merchant_processing.sweep_broadcast'=>true]);
        $gateway=$this->gateway();
        $hash='0x'.str_repeat('b',64);
        $this->mockSign($gateway,$hash,'ETH','0.00000000000000009','20');
        $gateway->shouldReceive('broadcast')->once()->andReturn(['hash'=>$hash,'status'=>'submitted']);
        $quote=$this->mockQuote([
            ['asset'=>'USDT','native'=>'ETH','amount_units'=>'100000000','asset_units'=>'100000000','native_units'=>'100','fee_units'=>'100'],
        ]);
        $executor=$this->executor($gateway,$quote);
        $executor->process($id);
        $this->assertSame('funding',$this->batch()->state);
        $this->assertSame('90',$this->transfer()->amount_units);
        $this->assertSame('0x'.str_repeat('4',40),$this->outbound()->sender);
        $executor->process($id);
        $executor->process($id);
        $this->mock(EthereumService::class)->shouldReceive('getTransactionInfo')->once()->andReturn($this->proof($this->outbound()));
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame('funded',$this->batch()->state);
        $this->assertNull($this->outbound()->active_sender);
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame('sweeping',$this->batch()->state);
        $sweep=DB::table('merchant_sweep_transfers')->where('purpose','sweep')->first();
        $this->assertSame('100000000',$sweep->amount_units);
        $this->assertSame(2,DB::table('merchant_sweep_transfers')->count());
        $this->assertSame(1,DB::table('merchant_sweep_transfers')->where('purpose','funding')->count());
    }

    public function test_stale_signed_transaction_is_not_sent(): void
    {
        $id=$this->ready();
        config(['merchant_processing.sweep_broadcast'=>true]);
        $gateway=$this->gateway();
        $this->mockSign($gateway,'0x'.str_repeat('a',64));
        $gateway->shouldNotReceive('broadcast');
        $executor=$this->executor($gateway);
        $executor->process($id);
        $executor->process($id);
        DB::table('merchant_sweep_transfers')->update(['signed_at'=>now()->subSeconds(61)]);
        $executor->process($id);
        $this->assertSame('review',$this->batch()->state);
        $this->assertNull($this->transfer()->broadcast_claimed_at);
        $this->assertNotNull($this->outbound()->active_sender);
    }

    public function test_other_merchant_cannot_be_signed(): void
    {
        $id=$this->ready();
        $gateway=$this->gateway();
        $gateway->shouldNotReceive('sign');
        $executor=$this->executor($gateway);
        DB::table('merchant_wallets')->where('id',2)->update(['merchant_id'=>2]);
        $this->assertSame('review',$executor->process($id));
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
    }

    public function test_sender_lock_blocks_claim(): void
    {
        $id=$this->ready();
        $gateway=$this->gateway();
        $gateway->shouldNotReceive('sign');
        $executor=$this->executor($gateway);
        DB::table('outgoing_transfer_attempts')->insert([
            'id'=>'84c3c4d8-6ab5-4dbf-9f4f-021b820702ba','user_id'=>1,'wallet_type'=>'merchant_wallet',
            'wallet_id'=>1,'network'=>'ethereum','sender'=>$this->address,'recipient'=>$this->sender,'asset'=>'ETH',
            'amount'=>'1','request_hash'=>str_repeat('a',64),'status'=>'processing','active_sender'=>hash('sha256','ethereum:'.$this->address),
            'created_at'=>now(),'updated_at'=>now()
        ]);
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame(0,DB::table('merchant_sweep_transfers')->count());
        DB::table('outgoing_transfer_attempts')->update(['status'=>'failed','active_sender'=>null]);
        $this->assertSame('retry',$executor->process($id));
        $this->assertSame(1,DB::table('merchant_sweep_transfers')->count());
    }

    public function test_modified_receipt_prevents_claim(): void
    {
        $id=$this->ready();
        DB::table('merchant_sweep_receipts')->update(['amount_units'=>'99999999']);
        $gateway=$this->gateway();
        $gateway->shouldNotReceive('sign');
        $this->assertSame('review',$this->executor($gateway)->process($id));
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
    }

    public function test_tron_native_sweep_is_collected_only_on_solid_matching_evidence(): void
    {
        $this->address='TBXSw8fM4jpQkGc6zZjsVABFpVN7UvXPdV';
        $this->sender='TLjCNWCDT5eP5de14tco1WgHs66BNqDLVQ';
        $main='TD5gsCwxykWsLN9aPrq2TAfNjByuZKYp4E';
        DB::table('merchant_wallets')->where('id',1)->update(['network'=>'tron','number'=>$this->address]);
        DB::table('merchant_wallets')->where('id',2)->update(['network'=>'tron','number'=>$main]);
        DB::table('merchant_transactions')->update(['network'=>'tron','wallet_to'=>$this->address]);
        DB::table('currencies')->update(['network'=>'tron','name'=>'TRX']);
        DB::table('crypto_scan_boundaries')->insert(['network'=>'tron','first_credit_block'=>100]);
        $credit=$this->receipt(1,'100000000',['network'=>'tron','asset'=>'TRX','token_address'=>null,'event_key'=>'native']);
        $this->assertSame('done',$this->planner()->plan($credit));
        $id=$this->batch()->id;
        $quote=$this->mockQuote([
            ['asset'=>'TRX','native'=>'TRX','amount_units'=>'100000000','asset_units'=>'103000000','native_units'=>'103000000','fee_units'=>'3000000'],
        ]);
        $this->assertSame('done',$quote->quote($id));
        config(['merchant_processing.sweep_broadcast'=>true]);
        $gateway=$this->gateway();
        $hash=str_repeat('a',64);
        $gateway->shouldReceive('sign')->once()->andReturn(['unsigned'=>'0a02abcd','signature'=>str_repeat('a',130),'hash'=>$hash]);
        $gateway->shouldReceive('verify')->once()->andReturn(['verified'=>true,'hash'=>$hash]);
        $gateway->shouldReceive('broadcast')->once()->andReturn(['hash'=>$hash,'status'=>'submitted']);
        $executor=$this->executor($gateway);
        $executor->process($id);
        $executor->process($id);
        $executor->process($id);
        Http::fake([
            'https://api.trongrid.io/walletsolidity/gettransactioninfobyid'=>Http::response(['id'=>$hash,'blockNumber'=>120]),
            'https://api.trongrid.io/walletsolidity/gettransactionbyid'=>Http::response([
                'txID'=>$hash,'ret'=>[['contractRet'=>'SUCCESS']],
                'raw_data'=>['contract'=>[['type'=>'TransferContract','parameter'=>['value'=>[
                    'owner_address'=>TransferEvidence::tronAddress($this->address),
                    'to_address'=>TransferEvidence::tronAddress($main),'amount'=>100000000
                ]]]]]
            ]),
        ]);
        $this->assertSame('done',$executor->process($id));
        $this->assertSame('collected',$this->batch()->state);
        $this->assertNull($this->outbound()->active_sender);
        Http::assertSentCount(2);
    }

    public function test_execute_queue_discovery_is_opt_in_and_durable(): void
    {
        $id=$this->ready();
        $tasks=app(MerchantProcessingTasks::class);
        config(['merchant_processing.sweep_execution'=>false]);
        $this->assertSame(0,$tasks->discover(200));
        config(['merchant_processing.sweep_execution'=>true]);
        $this->assertSame(1,$tasks->discover(200));
        $this->assertSame(0,$tasks->discover(200));
        Queue::fake();
        $this->assertSame(1,$tasks->dispatch(300));
        $task=DB::table('merchant_processing_tasks')->first();
        $this->assertSame('merchant-sweep-execute-ethereum',$task->queue);
        $this->assertSame($id,$task->subject_id);
        $tasks->run((int)$task->id,$task->lease_token);
        $this->assertSame('retry',DB::table('merchant_processing_tasks')->value('state'));
        $this->assertSame(MerchantSweepExecutor::SIGNING,$this->outbound()->status);
        Http::assertNothingSent();
    }
}
