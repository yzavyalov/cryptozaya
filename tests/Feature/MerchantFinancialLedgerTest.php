<?php

namespace Tests\Feature;

use App\Services\Operations\MerchantDepositProcessor;
use App\Services\Operations\Ledger\MerchantFinalizedBalanceProvider;
use App\Services\Operations\Ledger\MerchantLedgerCheckpoints;
use App\Services\Operations\Ledger\MerchantLedgerMovements;
use App\Services\Operations\Ledger\MerchantLedgerPayoutSettlement;
use App\Services\Operations\OutgoingReconciliationService;
use App\Services\Ethereum\EthereumService;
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

final class MerchantFinancialLedgerTest extends TestCase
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
            'database.connections.merchant_ledger_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
            'merchant_processing.enabled' => true,
            'merchant_processing.balance_refresh' => false,
            'merchant_processing.financial_ledger' => false,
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
        DB::purge('merchant_ledger_test');
        DB::setDefaultConnection('merchant_ledger_test');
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
            DB::purge('merchant_ledger_test');
            DB::setDefaultConnection($this->previous);
        }
        parent::tearDown();
    }



    private function proof(string $address,int $block,array $balances=[]): array
    {
        return ['network'=>'ethereum','address'=>$address,'block_number'=>$block,'block_hash'=>hash('sha256','block-'.$block),
            'method'=>'ethereum_finalized_hash','balances'=>array_replace(['ETH'=>'1000','USDT'=>'0','USDC'=>'0'],$balances)];
    }

    private function provider(): \Mockery\MockInterface
    {
        $p=\Mockery::mock(MerchantFinalizedBalanceProvider::class);
        $this->app->instance(MerchantFinalizedBalanceProvider::class,$p);
        return $p;
    }

    private function walletAddress(int $id): string { return DB::table('merchant_wallets')->where('id',$id)->value('number'); }

    private function open(int $walletId,array $balances=[],int $block=100): string
    {
        $p=$this->provider();
        $p->shouldReceive('read')->once()->with('ethereum',$this->walletAddress($walletId))->andReturn($this->proof($this->walletAddress($walletId),$block,$balances));
        $s=app(MerchantLedgerCheckpoints::class);
        $id=$s->request(1,$walletId,'opening');
        $this->assertSame('done',$s->process($id));
        $this->assertSame('candidate',DB::table('merchant_ledger_checkpoints')->where('id',$id)->value('state'));
        $this->assertSame('done',$s->approve(1,$id));
        return $id;
    }

    private function compare(int $walletId,int $block,array $balances): object
    {
        $p=$this->provider();
        $p->shouldReceive('read')->once()->andReturn($this->proof($this->walletAddress($walletId),$block,$balances));
        $service=app(MerchantLedgerCheckpoints::class);
        $id=$service->request(1,$walletId,'compare');
        $this->assertSame('done',$service->process($id));
        return DB::table('merchant_ledger_checkpoints')->where('id',$id)->first();
    }

    private function refused(callable $fn,string $message): void
    {
        try { $fn(); $this->fail('Expected operation to be refused.'); }
        catch (\RuntimeException $e) { $this->assertSame($message,$e->getMessage()); }
    }

    private function incoming(int $id,int $wallet,int $block,string $units,string $sender,?string $hash=null): void
    {
        DB::table('incoming_transfer_events')->insert([
            'id'=>$id,'network'=>'ethereum','tx_hash'=>$hash??hash('sha256','event-'.$id),'event_key'=>'log:0',
            'block_hash'=>hash('sha256','block-'.$block),'block_number'=>$block,'asset'=>'USDT',
            'token_address'=>'0xdac17f958d2ee523a2206206994597c13d831ec7',
            'sender'=>$sender,'recipient'=>$this->walletAddress($wallet),'amount_units'=>$units,'decimals'=>6,
            'payload_hash'=>hash('sha256','payload-'.$id),'status'=>'verified','created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    private function outgoing(int $wallet,string $recipient,string $status='confirmed',string $source='manual',?string $fingerprint=null): string
    {
        $id=(string)Str::uuid(); $sender=$this->walletAddress($wallet);
        DB::table('outgoing_transfer_attempts')->insert([
            'id'=>$id,'user_id'=>null,'source'=>$source,'merchant_id'=>1,'wallet_type'=>'merchant_wallet','wallet_id'=>$wallet,'network'=>'ethereum',
            'sender'=>$sender,'recipient'=>$recipient,'asset'=>'USDT','amount'=>'2','request_hash'=>$fingerprint??str_repeat('a',64),
            'status'=>$status,'tx_hash'=>$status==='payout_signing'?null:'0x'.hash('sha256',$id),
            'active_sender'=>in_array($status,['confirmed','failed'],true)?null:hash('sha256','ethereum:'.$sender),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        return $id;
    }

    private function evidence(string $status='confirmed',string $fee='100',int $block=103): \Mockery\MockInterface
    {
        $e=\Mockery::mock(OutgoingReconciliationService::class);
        $e->shouldReceive('finalizedAccountingEvidence')->once()->andReturn(['status'=>$status,'fee_units'=>$fee,
            'block_number'=>$block,'block_hash'=>hash('sha256','block-'.$block)]);
        $this->app->instance(OutgoingReconciliationService::class,$e);
        return $e;
    }

    public function test_disabled_and_opening_candidate_requires_explicit_approval(): void
    {
        $p=$this->provider();
        $s=app(MerchantLedgerCheckpoints::class);
        $this->refused(fn()=>$s->request(1,3,'opening'),'Ledger disabled or invalid request.');
        config(['merchant_processing.financial_ledger'=>true]);
        $p->shouldReceive('read')->once()->andReturn($this->proof($this->walletAddress(3),100,['USDT'=>'2000000']));
        $id=$s->request(1,3,'opening');
        $this->assertSame($id,$s->request(1,3,'opening'));
        app(MerchantProcessingTasks::class)->discover(100); app(MerchantProcessingTasks::class)->discover(100);
        $this->assertSame(1,DB::table('merchant_processing_tasks')->where('kind','ledger_checkpoint')->where('subject_id',$id)->count());
        $this->assertSame('done',$s->process($id)); $this->assertSame('done',$s->process($id));
        $this->assertSame(0,DB::table('merchant_ledger_openings')->count());
        $this->refused(fn()=>$s->approve(2,$id),'Opening candidate unavailable.');
        $this->assertSame('done',$s->approve(1,$id)); $this->assertSame('done',$s->approve(1,$id));
        $this->assertSame(1,DB::table('merchant_ledger_openings')->count());
        $this->assertSame(0,DB::table('merchant_ledger_entries')->count());
        $this->assertSame('2000000',json_decode(DB::table('merchant_ledger_openings')->value('opening_units'),true)['USDT']);
    }

    public function test_historical_receipt_is_not_recognized_twice_and_new_scanner_event_is_idempotent(): void
    {
        config(['merchant_processing.financial_ledger'=>true]);
        $this->open(1,['USDT'=>'1000000']);
        $this->incoming(1,1,100,'1000000',$this->sender);
        $this->incoming(2,1,101,'3000000',$this->sender);
        $service=app(MerchantLedgerMovements::class);
        $this->assertSame('done',$service->incoming(1));
        $this->assertSame('done',$service->incoming(2)); $this->assertSame('done',$service->incoming(2));
        $this->assertSame(1,DB::table('merchant_ledger_entries')->count());
        $this->assertSame('3000000',DB::table('merchant_ledger_entries')->value('amount_units'));
        $row=$this->compare(1,102,['USDT'=>'4000000']);
        $this->assertSame('matched',$row->state);
    }

    public function test_internal_transfer_has_one_debit_one_scanner_credit_and_native_gas(): void
    {
        config(['merchant_processing.financial_ledger'=>true]);
        $this->open(1,['USDT'=>'2000000']);
        $this->open(2);
        $id=$this->outgoing(1,$this->walletAddress(2));
        $hash=substr(DB::table('outgoing_transfer_attempts')->where('id',$id)->value('tx_hash'),2);
        $this->incoming(1,2,103,'2000000',$this->walletAddress(1),$hash);
        $this->evidence();
        $service=app(MerchantLedgerMovements::class);
        $this->assertSame('done',$service->outgoing($id)); $this->assertSame('done',$service->outgoing($id));
        $this->assertSame('done',$service->incoming(1)); $this->assertSame('done',$service->incoming(1));
        $this->assertSame(3,DB::table('merchant_ledger_entries')->count());
        $this->assertSame(2,DB::table('merchant_ledger_entries')->where('classification','internal')->count());
        $this->assertSame('100',DB::table('merchant_ledger_entries')->where('component','gas')->value('amount_units'));
        $this->assertSame('matched',$this->compare(1,104,['ETH'=>'900','USDT'=>'0'])->state);
        $this->assertSame('matched',$this->compare(2,104,['USDT'=>'2000000'])->state);
    }

    public function test_failed_finalized_transfer_debits_gas_only_and_mismatch_never_adjusts_ledger(): void
    {
        config(['merchant_processing.financial_ledger'=>true]);
        $this->open(1,['USDT'=>'2000000']);
        $id=$this->outgoing(1,$this->walletAddress(2),'failed');
        $this->evidence('failed','100');
        $this->assertSame('done',app(MerchantLedgerMovements::class)->outgoing($id));
        $this->assertSame(1,DB::table('merchant_ledger_entries')->count());
        $this->assertSame('gas',DB::table('merchant_ledger_entries')->value('component'));
        $r=$this->compare(1,104,['ETH'=>'800','USDT'=>'2000000']);
        $this->assertSame('mismatch',$r->state);
        $diff=json_decode($r->comparison,true)['ETH'];
        $this->assertSame('100',$diff['difference_units']); $this->assertSame('observed_lower',$diff['direction']);
        $this->assertSame(1,DB::table('merchant_ledger_entries')->count());
    }

    public function test_wrong_or_missing_finality_does_not_post_any_outgoing(): void
    {
        config(['merchant_processing.financial_ledger'=>true]);
        $this->open(1);
        $id=$this->outgoing(1,$this->walletAddress(2));
        $e=\Mockery::mock(OutgoingReconciliationService::class);
        $e->shouldReceive('finalizedAccountingEvidence')->once()->andReturn(null);
        $this->app->instance(OutgoingReconciliationService::class,$e);
        $this->assertSame('retry',app(MerchantLedgerMovements::class)->outgoing($id));
        $this->assertSame(0,DB::table('merchant_ledger_outgoing_proofs')->count());
    }

    public function test_ethereum_finalized_accounting_requires_exact_fee_and_block_hash(): void
    {
        $service=\Mockery::mock(EthereumService::class);
        $hash='0x'.str_repeat('a',64); $sender=$this->walletAddress(1); $recipient=$this->walletAddress(2);
        $tx=['found'=>true,'chain_id'=>'1','status'=>'confirmed','finalized'=>true,'confirmations'=>80,'hash'=>$hash,'from'=>$sender,
            'to'=>$recipient,'value_wei'=>'1000','input'=>'0x','block_number'=>100,'block_hash'=>'0x'.str_repeat('b',64),'fee_wei'=>'77'];
        $service->shouldReceive('getTransactionInfo')->twice()->with($hash)->andReturn($tx,array_replace($tx,['fee_wei'=>null]));
        $this->app->instance(EthereumService::class,$service);
        $row=(object)['wallet_type'=>'merchant_wallet','source'=>'manual','network'=>'ethereum','asset'=>'ETH','sender'=>$sender,
            'recipient'=>$recipient,'tx_hash'=>$hash,'amount'=>'0.000000000000001'];
        $e=app(OutgoingReconciliationService::class);
        $this->assertSame(['block_number'=>100,'block_hash'=>str_repeat('b',64),'fee_units'=>'77','status'=>'confirmed'],$e->finalizedAccountingEvidence($row));
        $this->assertNull($e->finalizedAccountingEvidence($row));
    }

    public function test_attached_payout_hold_retained_while_unknown_and_settled_only_on_finalized_proof(): void
    {
        config(['merchant_processing.financial_ledger'=>true,'merchant_processing.payout_reservations'=>true]);
        $this->open(3,['USDT'=>'10000000']);
        $q=\Mockery::mock(MerchantSweepQuoteProvider::class);
        $q->shouldReceive('quote')->once()->andReturn(OutgoingPreflight::describe('ethereum','USDT','2000000','10000000','1000','100'));
        $this->app->instance(MerchantSweepQuoteProvider::class,$q);
        $hold=app(MerchantPayoutReservations::class)->reserve(1,3,'P1','USDT','2',$this->walletAddress(2));
        $id=DB::transaction(function () use ($hold) {
            $id=$this->outgoing(3,$this->walletAddress(2),'payout_signing','merchant_payout',$hold->request_hash);
            app(MerchantLedgerPayoutSettlement::class)->attach(1,$hold->id,$id);
            return $id;
        });
        $this->assertSame('attached',DB::table('merchant_payout_reservations')->where('id',$hold->id)->value('state'));
        $this->assertFalse(app(MerchantPayoutReservations::class)->cancel(1,$hold->id));
        DB::table('outgoing_transfer_attempts')->where('id',$id)->update(['status'=>'unknown','tx_hash'=>'0x'.hash('sha256',$id)]);
        $this->assertSame('retry',app(MerchantLedgerMovements::class)->outgoing($id));
        $this->assertSame('attached',DB::table('merchant_payout_reservations')->where('id',$hold->id)->value('state'));
        DB::table('outgoing_transfer_attempts')->where('id',$id)->update(['status'=>'confirmed','active_sender'=>null]);
        $this->evidence('confirmed','90');
        $s=app(MerchantLedgerMovements::class);
        $this->assertSame('done',$s->outgoing($id)); $this->assertSame('done',$s->outgoing($id));
        $this->assertSame('confirmed',DB::table('merchant_payout_reservations')->where('id',$hold->id)->value('state'));
        $this->assertSame(2,DB::table('merchant_ledger_entries')->count());
    }

    public function test_rejected_standalone_payout_settlement_rolls_back_ledger_and_proof(): void
    {
        config(['merchant_processing.financial_ledger'=>true,'merchant_processing.payout_reservations'=>true]);
        $this->open(3,['USDT'=>'10000000']);
        $q=\Mockery::mock(MerchantSweepQuoteProvider::class);
        $q->shouldReceive('quote')->once()->andReturn(OutgoingPreflight::describe('ethereum','USDT','2000000','10000000','1000','100'));
        $this->app->instance(MerchantSweepQuoteProvider::class,$q);
        $hold=app(MerchantPayoutReservations::class)->reserve(1,3,'P-review','USDT','2',$this->walletAddress(2));
        $id=DB::transaction(function () use ($hold) {
            $id=$this->outgoing(3,$this->walletAddress(2),'payout_signing','merchant_payout',$hold->request_hash);
            app(MerchantLedgerPayoutSettlement::class)->attach(1,$hold->id,$id);
            return $id;
        });
        DB::table('outgoing_transfer_attempts')->where('id',$id)->update([
            'status'=>'confirmed','active_sender'=>null,'tx_hash'=>'0x'.hash('sha256',$id),
        ]);
        // An inconsistent hold must not leave a committed debit/proof on rejection.
        DB::table('merchant_payout_reservations')->where('id',$hold->id)->update(['request_hash'=>str_repeat('f',64)]);
        $this->evidence('confirmed','90');
        $this->assertSame('review',app(MerchantLedgerMovements::class)->outgoing($id));
        $this->assertSame(0,DB::table('merchant_ledger_entries')->count());
        $this->assertSame(0,DB::table('merchant_ledger_outgoing_proofs')->count());
        $this->assertSame('attached',DB::table('merchant_payout_reservations')->where('id',$hold->id)->value('state'));
        // Simulate operator reconciliation of the fixture, then prove a clean replay.
        DB::table('merchant_payout_reservations')->where('id',$hold->id)->update(['request_hash'=>$hold->request_hash]);
        $this->evidence('confirmed','90');
        $s=app(MerchantLedgerMovements::class);
        $this->assertSame('done',$s->outgoing($id));
        $this->assertSame('done',$s->outgoing($id));
        $this->assertSame(2,DB::table('merchant_ledger_entries')->count());
        $this->assertSame(1,DB::table('merchant_ledger_outgoing_proofs')->count());
        $this->assertSame('confirmed',DB::table('merchant_payout_reservations')->where('id',$hold->id)->value('state'));
    }

    public function test_tron_solid_read_exact_and_rejects_moving_head(): void
    {
        $address='TD5gsCwxykWsLN9aPrq2TAfNjByuZKYp4E';
        $hex=TransferEvidence::tronAddress($address);
        $block=fn($n)=>['blockID'=>str_pad(dechex($n),16,'0',STR_PAD_LEFT).str_repeat('a',48),'block_header'=>['raw_data'=>['number'=>$n]]];
        Http::fake([
            'https://api.trongrid.io/walletsolidity/getnowblock'=>Http::sequence()->push($block(100))->push($block(100))->push($block(100))->push($block(101)),
            'https://api.trongrid.io/walletsolidity/getaccount'=>Http::response(['address'=>$hex,'balance'=>123]),
            'https://api.trongrid.io/walletsolidity/triggerconstantcontract'=>Http::response(['result'=>['result'=>true],'constant_result'=>[str_pad('20000000000001',64,'0',STR_PAD_LEFT)]]),
        ]);
        $provider=new MerchantFinalizedBalanceProvider();
        $proof=MerchantFinalizedBalanceProvider::validate($provider->read('tron',$address),'tron',$address);
        $this->assertSame('tron_solid_bracket',$proof['method']);
        $this->assertSame(['TRX'=>'123','USDT'=>'9007199254740993'],$proof['balances']);
        $this->refused(fn()=>$provider->read('tron',$address),'Solid head changed during read.');
    }

    public function test_checkpoint_rejects_conflicting_same_block_observation(): void
    {
        config(['merchant_processing.financial_ledger'=>true]);
        $this->open(3,['USDT'=>'100']);
        $p=$this->provider();
        $p->shouldReceive('read')->once()->andReturn($this->proof($this->walletAddress(3),100,['USDT'=>'101']));
        $service=app(MerchantLedgerCheckpoints::class);
        $id=$service->request(1,3,'compare');
        $this->assertSame('review',$service->process($id));
        $this->assertSame('review',DB::table('merchant_ledger_checkpoints')->where('id',$id)->value('state'));
        $this->assertSame('100',json_decode(DB::table('merchant_ledger_openings')->where('wallet_id',3)->value('opening_units'),true)['USDT']);
    }
}
