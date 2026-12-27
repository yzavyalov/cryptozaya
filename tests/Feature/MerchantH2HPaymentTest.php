<?php

namespace Tests\Feature;

use App\Services\Ethereum\EthereumService;
use App\Services\Tron\TronService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class MerchantH2HPaymentTest extends TestCase
{
    private ?string $previous=null;
    private const TOKEN='local-h2h-test-token';
    private const OTHER='local-h2h-other-token';
    private const ADDRESS='0x1111111111111111111111111111111111111111';
    private const TRON='TXd9duqtcyyj4pBCKvXKNqmazxxDw5SdBa';
    private const USDT='0xdac17f958d2ee523a2206206994597c13d831ec7';
    private const USDC='0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48';

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite required.');
        $this->previous=DB::getDefaultConnection();
        config(['database.connections.h2h_memory'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'','foreign_key_constraints'=>true],
            'merchant_payment_links.enabled'=>true,'merchant_processing.enabled'=>false,
            'merchant_processing.deposit_expiry_minutes'=>30,'merchant_callbacks.enabled'=>false,
            'services.ethereum.tokens.usdt'=>self::USDT,'services.ethereum.tokens.usdc'=>self::USDC,
            'wallet_crypto.key'=>'local-h2h-key','cache.default'=>'array']);
        DB::purge('h2h_memory');
        DB::setDefaultConnection('h2h_memory');
        $this->assertSame(':memory:',DB::connection()->getDatabaseName());
        $this->assertSame('sqlite',DB::connection()->getDriverName());
        Http::fake();
        Http::preventStrayRequests();
        Schema::create('users',fn(Blueprint $t)=>$t->id());
        Schema::create('merchants',function(Blueprint $t){$t->id();$t->integer('status');$t->string('token');$t->timestamps();});
        Schema::create('wallets',function(Blueprint $t){$t->id();$t->string('network');$t->string('number');});
        Schema::create('merchant_wallets',function(Blueprint $t){
            $t->id();$t->unsignedBigInteger('merchant_id');$t->string('network');$t->string('number');$t->integer('status');
            $t->string('merchant_transaction_id')->nullable();$t->string('merchant_user_id')->nullable();
            $t->string('hex')->nullable();$t->string('public_key')->nullable();$t->text('private_key')->nullable();$t->timestamps();
        });
        Schema::create('currencies',function(Blueprint $t){$t->id();$t->string('name');$t->string('network');});
        Schema::create('merchant_transactions',function(Blueprint $t){
            $t->id();$t->unsignedBigInteger('merchant_id');$t->integer('type_transactions');$t->integer('status');$t->string('network');
            $t->string('wallet_to');$t->string('wallet_from')->nullable();$t->string('merchant_system_transaction_id');
            $t->string('merchant_system_user_id');$t->string('sum');$t->unsignedBigInteger('currency_id');$t->timestamps();
        });
        Schema::create('merchant_deposit_requests',function(Blueprint $t){
            $t->id();$t->unsignedBigInteger('merchant_id');$t->unsignedBigInteger('merchant_transaction_id')->unique();
            $t->string('request_key');$t->string('request_hash');$t->timestamps();$t->unique(['merchant_id','request_key']);
        });
        foreach ([
            '2026_12_15_230000_create_incoming_transfer_events_table.php',
            '2026_12_15_235000_create_incoming_transfer_credits_table.php',
            '2026_12_16_000000_create_merchant_callback_outbox_table.php',
            '2026_12_26_170000_support_multiple_merchant_deposit_receipts.php',
            '2026_12_27_180000_create_merchant_integration_settings.php',
            '2026_12_27_190000_add_merchant_deposit_payment_context.php',
        ] as $migration) (require database_path('migrations/'.$migration))->up();
        foreach ([1=>self::TOKEN,2=>self::OTHER] as $id=>$token)
            DB::table('merchants')->insert(['id'=>$id,'status'=>2,'token'=>hash('sha256',$token)]);
        foreach (['ETH'=>'ethereum','USDT (erc20)'=>'ethereum','USDC (erc20)'=>'ethereum','TRX'=>'tron','USDT (trc20)'=>'tron'] as $name=>$network)
            DB::table('currencies')->insert(['name'=>$name,'network'=>$network]);
        $this->settings(['trust','metamask','tronlink','okx']);
    }

    protected function tearDown(): void
    {
        if ($this->previous!==null) {
            DB::purge('h2h_memory');
            DB::setDefaultConnection($this->previous);
        }
        parent::tearDown();
    }

    private function settings(array $wallets,string $mode='h2h',int $merchant=1): void
    {
        DB::table('merchant_integration_settings')->updateOrInsert(['merchant_id'=>$merchant],
            ['integration_mode'=>$mode,'payment_wallets'=>json_encode($wallets,JSON_THROW_ON_ERROR)]);
    }

    private function gateway(string $network='ethereum',array $addresses=[self::ADDRESS]): void
    {
        $service=\Mockery::mock($network==='ethereum'?EthereumService::class:TronService::class);
        $responses=array_map(fn($a)=>['address'=>$a,'hex'=>$network==='ethereum'?$a:\App\Services\Operations\TransferEvidence::tronAddress($a),
            'publicKey'=>'04'.str_repeat('a',128),'encrypted_private_key'=>['iv'=>str_repeat('b',24),'tag'=>str_repeat('c',32),'content'=>str_repeat('d',128)]],$addresses);
        if ($responses===[]) $service->shouldNotReceive('createWallet');
        else $service->shouldReceive('createWallet')->times(count($responses))->andReturn(...$responses);
        $this->app->instance($network==='ethereum'?EthereumService::class:TronService::class,$service);
    }

    private function create(array $overrides=[],string $token=self::TOKEN)
    {
        return $this->postJson('/api/deposit',$overrides+['transaction_id'=>'order-1','currency'=>'USDT (erc20)','amount'=>'100.123456','user_id'=>17],
            ['Authorization'=>'Bearer '.$token]);
    }

    private function depositStatus(int $id=1,string $token=self::TOKEN)
    {
        return $this->getJson('/api/deposits/'.$id,['Authorization'=>'Bearer '.$token]);
    }

    private function credit(string $units,int $id=1): void
    {
        $event=DB::table('incoming_transfer_events')->insertGetId(['network'=>'ethereum','asset'=>'USDT','tx_hash'=>hash('sha256','tx-'.$id),
            'event_key'=>'log:0','block_hash'=>str_repeat('5',64),'block_number'=>100+$id,'sender'=>'0x'.str_repeat('2',40),
            'recipient'=>self::ADDRESS,'amount_units'=>$units,'decimals'=>6,'payload_hash'=>hash('sha256','payload-'.$id),
            'status'=>'credited','created_at'=>now(),'updated_at'=>now()]);
        DB::table('incoming_transfer_credits')->insert(['incoming_transfer_event_id'=>$event,'wallet_type'=>'merchant','wallet_id'=>1,
            'merchant_id'=>1,'merchant_transaction_id'=>1,'network'=>'ethereum','asset'=>'USDT','amount_units'=>$units,'decimals'=>6]);
    }

    public function test_erc20_payment_encodes_exact_amount_qr_and_selected_wallets(): void
    {
        $this->gateway();
        $r=$this->create(['address'=>'0x'.str_repeat('9',40),'wallets'=>['coinbase']])->assertCreated()
            ->assertJsonPath('address',self::ADDRESS)->assertJsonPath('payment.remaining_units','100123456')
            ->assertJsonPath('payment.asset','USDT')->assertJsonPath('payment.contract',self::USDT)
            ->assertJsonPath('payment.qr_code.payload',self::ADDRESS)->assertJsonPath('payment.wallet_links.0.id','trust')
            ->assertJsonPath('payment.wallet_links.1.id','metamask')
            ->assertJsonPath('payment.unavailable_wallets.0.id','tronlink')->assertJsonPath('payment.unavailable_wallets.1.reason','adapter_not_available');
        $p=$r->json('payment');
        $tail=self::USDT.'@1/transfer?address='.self::ADDRESS.'&uint256=100123456';
        $this->assertSame('ethereum:'.$tail,$p['payment_uri']);
        $this->assertSame('https://link.metamask.io/send/'.$tail,$p['wallet_links'][1]['url']);
        parse_str(parse_url($p['wallet_links'][0]['url'],PHP_URL_QUERY),$query);
        $this->assertSame(['asset'=>'c60_t'.self::USDT,'address'=>self::ADDRESS,'amount'=>'100.123456'],$query);
        $svg=base64_decode(substr($p['qr_code']['data_uri'],strlen('data:image/svg+xml;base64,')),true);
        $this->assertStringContainsString('<svg',$svg);
        $this->assertStringNotContainsString('private_key',$r->getContent());
        $this->assertStringNotContainsString('local-h2h-key',$r->getContent());
        $this->assertStringContainsString('no-store',$r->headers->get('Cache-Control'));
        Http::assertNothingSent();
    }

    public function test_order_replay_keeps_address_preferences_and_conflict_is_rejected(): void
    {
        $this->gateway();
        $first=$this->create()->assertCreated();
        $this->settings(['coinbase'],'redirect');
        $again=$this->create(['amount'=>'100.123456'])->assertOk();
        $this->assertSame($first->json('payment'),$again->json('payment'));
        $this->create(['amount'=>'99'])->assertStatus(409)->assertJsonPath('code','IDEMPOTENCY_CONFLICT');
        $this->create(['transaction_id'=>'order-2'])->assertStatus(409)->assertJsonPath('code','REDIRECT_NOT_AVAILABLE');
        $this->assertSame(1,DB::table('merchant_wallets')->count());
        $this->assertSame(1,DB::table('merchant_deposit_requests')->count());
        Http::assertNothingSent();
    }

    public function test_unique_address_per_new_order_and_cross_tenant_status(): void
    {
        $otherAddress='0x'.str_repeat('3',40);
        $this->gateway('ethereum',[self::ADDRESS,$otherAddress]);
        $this->create()->assertCreated();
        $this->create(['transaction_id'=>'order-2'])->assertCreated()->assertJsonPath('address',$otherAddress);
        $this->depositStatus(1,self::OTHER)->assertNotFound();
        $this->depositStatus(1,'wrong')->assertUnauthorized();
        $this->depositStatus(1)->assertOk()->assertJsonPath('payment.address',self::ADDRESS);
        $this->assertSame(2,DB::table('merchant_wallets')->count());
    }

    public function test_native_eth_exact_wei_and_usdc_contract_selection(): void
    {
        $this->gateway('ethereum',[self::ADDRESS,'0x'.str_repeat('3',40)]);
        $first=$this->create(['currency'=>'ETH','amount'=>'0.123456789012345678'])->assertCreated();
        $first->assertJsonPath('payment.remaining_units','123456789012345678')
            ->assertJsonPath('payment.payment_uri','ethereum:'.self::ADDRESS.'@1?value=123456789012345678');
        $this->create(['transaction_id'=>'order-2','currency'=>'USDC (erc20)','amount'=>'1'])->assertCreated()
            ->assertJsonPath('payment.contract',self::USDC)->assertJsonPath('payment.remaining_units','1000000');
    }

    public function test_tron_trust_token_and_tronlink_manual_open_no_wrong_chain(): void
    {
        $this->gateway('tron',[self::TRON]);
        $r=$this->create(['currency'=>'USDT (trc20)','amount'=>'25.000001'])->assertCreated()
            ->assertJsonPath('payment.chain_id','728126428')->assertJsonPath('payment.payment_uri',null)
            ->assertJsonPath('payment.wallet_links.1.id','tronlink')->assertJsonPath('payment.wallet_links.1.kind','open_wallet')
            ->assertJsonPath('payment.unavailable_wallets.0.id','metamask');
        parse_str(parse_url($r->json('payment.wallet_links.0.url'),PHP_URL_QUERY),$query);
        $this->assertSame('c195_tTR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',$query['asset']);
        $this->assertSame(self::TRON,$query['address']);
        $this->assertSame('25.000001',$query['amount']);
        parse_str(parse_url($r->json('payment.wallet_links.1.url'),PHP_URL_QUERY),$open);
        $this->assertSame('open',json_decode($open['param'],true)['action']);
    }

    public function test_partial_exact_and_overpaid_status_never_reissues_payment_after_completion(): void
    {
        $this->gateway();
        $this->create()->assertCreated();
        $this->credit('40000001');
        $this->depositStatus()->assertOk()->assertJsonPath('payment_status','partially_paid')
            ->assertJsonPath('payment.remaining_amount','60.123455')->assertJsonPath('payment.remaining_units','60123455');
        $this->credit('60123455',2);
        DB::table('merchant_transactions')->where('id',1)->update(['status'=>2]);
        $this->depositStatus()->assertOk()->assertJsonPath('payment_status','paid')->assertJsonPath('payment.payable',false)
            ->assertJsonPath('payment.qr_code',null)->assertJsonCount(0,'payment.wallet_links');
        $this->credit('1',3);
        $this->depositStatus()->assertOk()->assertJsonPath('payment_status','overpaid')->assertJsonPath('payment.remaining_units','0');
    }

    public function test_expired_order_suppresses_links_even_if_partially_paid(): void
    {
        $this->gateway();
        $this->create()->assertCreated();
        $this->credit('1');
        DB::table('merchant_deposit_requests')->update(['expires_at'=>now()->subMinute()]);
        $this->depositStatus()->assertOk()->assertJsonPath('payment_status','partially_paid')
            ->assertJsonPath('payment.payable',false)->assertJsonPath('payment.qr_code',null)->assertJsonCount(0,'payment.wallet_links');
    }

    public function test_disabled_flag_preserves_existing_api_and_never_retrofits_legacy_order(): void
    {
        config(['merchant_payment_links.enabled'=>false]);
        $this->gateway();
        $r=$this->create()->assertCreated();
        $this->assertArrayNotHasKey('payment',$r->json());
        $this->assertNull(DB::table('merchant_deposit_requests')->value('payment_context'));
        config(['merchant_payment_links.enabled'=>true]);
        $this->assertArrayNotHasKey('payment',$this->create()->assertOk()->json());
    }

    public function test_invalid_contract_and_redirect_fail_before_creating_wallet(): void
    {
        $this->gateway('ethereum',[]);
        config(['services.ethereum.tokens.usdt'=>'0x'.str_repeat('9',40)]);
        $this->create()->assertStatus(503);
        config(['services.ethereum.tokens.usdt'=>self::USDT]);
        $this->settings(['trust'],'redirect');
        $this->create()->assertStatus(409);
        $this->assertSame(0,DB::table('merchant_wallets')->count());
    }

    public function test_case_insensitive_ethereum_collision_and_status_without_unsafe_instructions(): void
    {
        $address='0x'.str_repeat('a',40);
        $this->gateway('ethereum',[$address,self::ADDRESS]);
        DB::table('wallets')->insert(['network'=>'ethereum','number'=>'0x'.str_repeat('A',40)]);
        $this->create()->assertStatus(503);
        $this->assertSame(0,DB::table('merchant_deposit_requests')->count());
        $this->create()->assertCreated();
        DB::table('merchant_wallets')->where('network','ethereum')->update(['merchant_id'=>2]);
        $id=DB::table('merchant_transactions')->value('id');
        $this->depositStatus((int)$id)->assertOk()->assertJsonPath('payment',null)
            ->assertJsonPath('payment_error','PAYMENT_INSTRUCTIONS_UNAVAILABLE');
    }

    public function test_malformed_wallet_gateway_response_rolls_back_order(): void
    {
        $service=\Mockery::mock(EthereumService::class);
        $service->shouldReceive('createWallet')->once()->andReturn(['address'=>self::ADDRESS,
            'hex'=>'0x'.str_repeat('9',40),'publicKey'=>'04'.str_repeat('a',128),
            'encrypted_private_key'=>['iv'=>str_repeat('b',24),'tag'=>str_repeat('c',32),'content'=>str_repeat('d',128)]]);
        $this->app->instance(EthereumService::class,$service);
        $this->create()->assertStatus(503);
        $this->assertSame(0,DB::table('merchant_wallets')->count());
        $this->assertSame(0,DB::table('merchant_transactions')->count());
        $this->assertSame(0,DB::table('merchant_deposit_requests')->count());
    }

    public function test_native_tron_payment_uses_native_asset_id(): void
    {
        $this->gateway('tron',[self::TRON]);
        $r=$this->create(['currency'=>'TRX','amount'=>'2.000001'])->assertCreated()
            ->assertJsonPath('payment.contract',null)->assertJsonPath('payment.remaining_units','2000001');
        parse_str(parse_url($r->json('payment.wallet_links.0.url'),PHP_URL_QUERY),$query);
        $this->assertSame('c195',$query['asset']);
        $this->assertSame('2.000001',$query['amount']);
    }

    public function test_empty_wallet_selection_returns_qr_but_no_links(): void
    {
        $this->settings([]);
        $this->gateway();
        $this->create()->assertCreated()->assertJsonPath('payment.qr_code.payload',self::ADDRESS)
            ->assertJsonCount(0,'payment.wallet_links')->assertJsonCount(0,'payment.unavailable_wallets');
    }
}
