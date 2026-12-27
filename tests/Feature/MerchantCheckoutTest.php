<?php

namespace Tests\Feature;

use App\Services\Ethereum\EthereumService;
use App\Services\Tron\TronService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class MerchantCheckoutTest extends TestCase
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
            'merchant_payment_links.enabled'=>true,'merchant_checkout.enabled'=>true,
            'merchant_checkout.base_url'=>'https://checkout.example.test','merchant_checkout.access_minutes'=>20160,
            'merchant_checkout.return_urls'=>[1=>'https://shop.example.test/orders'],
            'app.key'=>'base64:'.base64_encode(str_repeat('C',32)), 'session.driver'=>'array',
            'merchant_processing.enabled'=>false,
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
            '2026_12_27_200000_add_merchant_checkout_access.php',
        ] as $migration) (require database_path('migrations/'.$migration))->up();
        foreach ([1=>self::TOKEN,2=>self::OTHER] as $id=>$token)
            DB::table('merchants')->insert(['id'=>$id,'status'=>2,'token'=>hash('sha256',$token)]);
        foreach (['ETH'=>'ethereum','USDT (erc20)'=>'ethereum','USDC (erc20)'=>'ethereum','TRX'=>'tron','USDT (trc20)'=>'tron'] as $name=>$network)
            DB::table('currencies')->insert(['name'=>$name,'network'=>$network]);
        $this->settings(['trust','metamask','tronlink','okx'],'redirect');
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

    private function checkoutPath($response): string
    {
        $url=$response->json('checkout_url');
        $this->assertIsString($url);
        $this->assertMatchesRegularExpression('#^https://checkout\.example\.test/pay/[a-f0-9]{64}$#D',$url);
        return parse_url($url,PHP_URL_PATH);
    }

    public function test_redirect_create_returns_stable_capability_and_public_page_is_private_data_free(): void
    {
        $this->gateway();
        $r=$this->create()->assertCreated()->assertJsonPath('integration_mode','redirect');
        $this->assertArrayNotHasKey('payment',$r->json());
        $path=$this->checkoutPath($r);
        $token=basename($path);
        $stored=DB::table('merchant_deposit_requests')->first();
        $this->assertSame(hash('sha256',$token),$stored->checkout_token_hash);
        $this->assertStringNotContainsString($token,$stored->checkout_token_cipher);
        $this->assertSame($r->json('checkout_url'),$this->create()->assertOk()->json('checkout_url'));
        $this->assertSame($r->json('checkout_url'),$this->depositStatus()->assertOk()->json('checkout_url'));
        $html=$this->get($path)->assertOk()->assertSee('100.123456')->assertSee(self::ADDRESS)
            ->assertSee('Trust Wallet')->assertSee('MetaMask')->assertSee('data:image/svg+xml;base64,')
            ->assertDontSee('OKX Wallet')->assertDontSee(self::TOKEN)->assertDontSee('order-1')
            ->assertDontSee('local-h2h-key')->assertDontSee('private_key')->assertDontSee('Return to merchant');
        $this->assertStringContainsString('no-store',$html->headers->get('Cache-Control'));
        $this->assertSame('no-referrer',$html->headers->get('Referrer-Policy'));
        $this->assertStringContainsString("frame-ancestors 'none'",$html->headers->get('Content-Security-Policy'));
        $this->assertSame('DENY',$html->headers->get('X-Frame-Options'));
        $poll=$this->getJson($path.'/status')->assertOk()->assertJsonPath('payable',true)->assertJsonPath('remaining_amount','100.123456');
        $this->assertArrayNotHasKey('payment',$poll->json());
        $this->assertArrayNotHasKey('address',$poll->json());
        $this->assertArrayNotHasKey('return_url',$poll->json());
        $this->assertArrayNotHasKey('merchant_id',$poll->json());
        $this->assertStringContainsString($poll->json('revision'),$html->getContent());
        $this->assertSame(1,DB::table('merchant_wallets')->count());
        Http::assertNothingSent();
    }

    public function test_preferences_and_token_are_immutable_for_replay_and_new_orders_have_distinct_tokens(): void
    {
        $this->gateway('ethereum',[self::ADDRESS,'0x'.str_repeat('3',40)]);
        $first=$this->create()->assertCreated();
        $this->settings(['trust'],'redirect');
        $again=$this->create()->assertOk();
        $this->assertSame($first->json('checkout_url'),$again->json('checkout_url'));
        $this->get($this->checkoutPath($again))->assertOk()->assertSee('MetaMask');
        $second=$this->create(['transaction_id'=>'order-2'])->assertCreated();
        $this->assertNotSame($first->json('checkout_url'),$second->json('checkout_url'));
        $this->get($this->checkoutPath($second))->assertOk()->assertDontSee('MetaMask');
        $this->settings(['trust'],'h2h');
        $this->create(['amount'=>'99'])->assertStatus(409)->assertJsonPath('code','IDEMPOTENCY_CONFLICT');
        $this->assertSame(2,DB::table('merchant_deposit_requests')->count());
    }

    public function test_unknown_capability_cross_tenant_api_and_public_post_are_denied(): void
    {
        $this->gateway();
        $path=$this->checkoutPath($this->create()->assertCreated());
        $this->get('/pay/'.str_repeat('f',64))->assertNotFound();
        $this->getJson('/pay/'.str_repeat('f',64).'/status')->assertNotFound();
        $this->get('/pay/1')->assertNotFound();
        $this->depositStatus(1,self::OTHER)->assertNotFound();
        $this->postJson($path,['amount'=>'1'])->assertStatus(405);
        $this->get($path.'?amount=1&address=0x'.str_repeat('9',40))->assertOk()->assertSee('100.123456')->assertDontSee('0x'.str_repeat('9',40));
        Http::assertNothingSent();
    }

    public function test_partial_receipts_change_revision_and_confirmed_receipts_remove_payment_controls(): void
    {
        $this->gateway();
        $path=$this->checkoutPath($this->create()->assertCreated());
        $before=$this->getJson($path.'/status')->assertOk()->json('revision');
        $this->credit('40000001');
        $partial=$this->getJson($path.'/status')->assertOk()->assertJsonPath('payment_status','partially_paid')
            ->assertJsonPath('remaining_amount','60.123455');
        $this->assertNotSame($before,$partial->json('revision'));
        $this->get($path)->assertOk()->assertSee('60.123455')->assertSee('Partial payment received')->assertDontSee('Return to merchant');
        $this->credit('60123455',2);
        DB::table('merchant_transactions')->update(['status'=>2]);
        $this->getJson($path.'/status')->assertOk()->assertJsonPath('payable',false)->assertJsonPath('payment_status','paid');
        $this->get($path)->assertOk()->assertSee('Payment confirmed')->assertSee('Return to merchant')
            ->assertSee('https://shop.example.test/orders')->assertDontSee('data:image/svg+xml;base64,')->assertDontSee('trust://send');
        $this->credit('1',3);
        $this->getJson($path.'/status')->assertOk()->assertJsonPath('payment_status','overpaid')->assertJsonPath('remaining_amount','0');
    }

    public function test_expired_partial_order_keeps_reporting_receipts_without_payment_links(): void
    {
        $this->gateway();
        $path=$this->checkoutPath($this->create()->assertCreated());
        $this->credit('1');
        DB::table('merchant_deposit_requests')->update(['expires_at'=>now()->subMinute()]);
        $this->getJson($path.'/status')->assertOk()->assertJsonPath('payable',false)->assertJsonPath('received_amount','0.000001');
        $this->get($path)->assertOk()->assertSee('Payment expired')->assertDontSee('data:image/svg+xml;base64,')->assertDontSee('Return to merchant');
    }

    public function test_public_access_expiry_does_not_cancel_deposit_or_api_status(): void
    {
        $this->gateway();
        $path=$this->checkoutPath($this->create()->assertCreated());
        DB::table('merchant_deposit_requests')->update(['checkout_access_until'=>now()->subMinute()]);
        $this->get($path)->assertNotFound();
        $this->getJson($path.'/status')->assertNotFound();
        $this->depositStatus()->assertOk()->assertJsonPath('checkout_url',null)->assertJsonPath('payment_status','pending');
        $this->assertSame(1,(int)DB::table('merchant_transactions')->value('status'));
        $this->assertSame(1,DB::table('merchant_wallets')->count());
    }

    public function test_disabling_checkout_and_merchant_suspension_hide_public_links(): void
    {
        $this->gateway();
        $path=$this->checkoutPath($this->create()->assertCreated());
        config(['merchant_checkout.enabled'=>false]);
        $this->get($path)->assertNotFound();
        $this->depositStatus()->assertOk()->assertJsonPath('checkout_url',null);
        $this->create(['transaction_id'=>'order-2'])->assertStatus(409);
        config(['merchant_checkout.enabled'=>true]);
        DB::table('merchants')->where('id',1)->update(['status'=>3]);
        $this->get($path)->assertNotFound();
        $this->getJson($path.'/status')->assertNotFound();
    }

    public function test_corrupt_token_binding_and_wallet_identity_fail_closed(): void
    {
        $this->gateway();
        $path=$this->checkoutPath($this->create()->assertCreated());
        $original=DB::table('merchant_deposit_requests')->value('checkout_token_cipher');
        DB::table('merchant_deposit_requests')->update(['checkout_token_cipher'=>\Illuminate\Support\Facades\Crypt::encryptString(
            json_encode(['merchant'=>2,'order'=>1,'token'=>basename($path)],JSON_THROW_ON_ERROR))]);
        $this->get($path)->assertNotFound();
        $this->depositStatus()->assertOk()->assertJsonPath('payment_error','PAYMENT_INSTRUCTIONS_UNAVAILABLE');
        DB::table('merchant_deposit_requests')->update(['checkout_token_cipher'=>$original]);
        DB::table('merchant_wallets')->update(['merchant_id'=>2]);
        $this->get($path)->assertStatus(503)->assertDontSee(self::ADDRESS);
        $this->getJson($path.'/status')->assertStatus(503);
    }

    public function test_return_destination_is_operator_approved_and_can_be_revoked(): void
    {
        $this->gateway();
        $path=$this->checkoutPath($this->create(['return_url'=>'https://evil.example.test'])->assertCreated());
        $this->credit('100123456');
        DB::table('merchant_transactions')->update(['status'=>2]);
        $this->get($path.'?return_url=https://evil.example.test')->assertOk()->assertSee('https://shop.example.test/orders')
            ->assertDontSee('evil.example.test');
        config(['merchant_checkout.return_urls'=>[1=>'https://other.example.test']]);
        $this->get($path)->assertOk()->assertDontSee('Return to merchant')->assertDontSee('other.example.test');
    }

    public function test_unsafe_origin_rejected_before_gateway_call(): void
    {
        $this->gateway('ethereum',[]);
        foreach (['http://checkout.example.test','https://checkout.example.test/path','https://user@checkout.example.test','https://checkout.example.test?x=1',null] as $base) {
            config(['merchant_checkout.base_url'=>$base]);
            $this->create()->assertStatus(503);
        }
        $this->assertSame(0,DB::table('merchant_wallets')->count());
    }

    public function test_h2h_order_does_not_issue_checkout_access(): void
    {
        $this->settings(['trust'],'h2h');
        $this->gateway();
        $r=$this->create()->assertCreated()->assertJsonPath('payment.mode','h2h');
        $this->assertArrayNotHasKey('checkout_url',$r->json());
        $this->assertNull(DB::table('merchant_deposit_requests')->value('checkout_token_hash'));
    }

    public function test_status_mismatch_never_shows_payment_or_success(): void
    {
        $this->gateway();
        $path=$this->checkoutPath($this->create()->assertCreated());
        DB::table('merchant_transactions')->update(['status'=>2]);
        $this->getJson($path.'/status')->assertOk()->assertJsonPath('payment_status','review_required')->assertJsonPath('payable',false);
        $this->get($path)->assertOk()->assertSee('Payment under review')->assertDontSee('Return to merchant')
            ->assertDontSee('data:image/svg+xml;base64,');
    }
}
