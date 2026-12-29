<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class MerchantSandboxCheckoutTest extends TestCase
{
    private string $previousConnection;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite required');
        $this->previousConnection=DB::getDefaultConnection();
        config([
            'database.connections.sandbox_checkout_test'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'','foreign_key_constraints'=>true],
            'cache.default'=>'array','session.driver'=>'array',
            'app.key'=>'base64:'.base64_encode(str_repeat('S',32)),
            'merchant_sandbox_checkout.enabled'=>true,
            'merchant_sandbox_checkout.base_url'=>'https://sandbox.example.com',
            'merchant_sandbox_checkout.access_minutes'=>60,
            'sandbox_callbacks.enabled'=>false,
            'merchant_callbacks.enabled'=>false,
        ]);
        DB::purge('sandbox_checkout_test');
        DB::setDefaultConnection('sandbox_checkout_test');
        $this->assertSame(':memory:',DB::connection()->getDatabaseName());
        $this->assertSame('sqlite',DB::connection()->getDriverName());
        Http::fake();
        Http::preventStrayRequests();
        Schema::create('merchants',function(Blueprint $t){
            $t->id();$t->string('name');$t->integer('status');$t->string('token')->nullable();$t->timestamps();
        });
        foreach ([
            '2026_12_16_020000_create_merchant_sandbox_transactions_table.php',
            '2026_12_16_030000_create_merchant_sandbox_callback_outbox_table.php',
            '2026_12_27_210000_add_sandbox_checkout_context.php',
        ] as $file) (require database_path('migrations/'.$file))->up();
        foreach ([1,2,3] as $i) DB::table('merchants')->insert(['id'=>$i,'name'=>'Test '.$i,'status'=>$i===1?1:($i===2?2:3),'token'=>hash('sha256','sandbox-token-'.$i)]);
        // No real wallets, transactions, ledger or gateway tables exist here.
    }

    protected function tearDown(): void
    {
        if (isset($this->previousConnection)) {
            DB::purge('sandbox_checkout_test');
            DB::setDefaultConnection($this->previousConnection);
        }
        parent::tearDown();
    }

    private function authHeaders(int $merchant=1): array {return ['Authorization'=>'Bearer sandbox-token-'.$merchant];}
    private function payload(array $overrides=[]): array
    {
        return array_replace(['transaction_id'=>'sandbox-001','user_id'=>123,'currency'=>'USDT (trc20)',
            'amount'=>'12.50','integration_mode'=>'redirect'],$overrides);
    }
    private function createOrder(array $overrides=[]): array
    {
        return $this->postJson('/api/sandbox/deposit',$this->payload($overrides),$this->authHeaders())->assertCreated()->json();
    }
    private function path(array $order): string {return parse_url($order['checkout_url'],PHP_URL_PATH);}
    private function operation(array $order): string {return '/api/sandbox/transactions/'.$order['operation_id'];}
    private function simulate(array $order,string $amount,int $merchant=1)
    {
        return $this->postJson($this->operation($order).'/simulate',['received_amount'=>$amount],$this->authHeaders($merchant));
    }

    public function test_create_public_checkout_is_read_only_private_and_replay_stable(): void
    {
        $order=$this->createOrder();
        $this->assertTrue($order['sandbox']);
        $this->assertNull($order['address']);
        $this->assertNull($order['txHash']);
        $this->assertSame('pending',$order['payment_status']);
        $this->assertStringStartsWith('https://sandbox.example.com/sandbox-pay/',$order['checkout_url']);
        $this->postJson('/api/sandbox/deposit',$this->payload(),$this->authHeaders())->assertOk()->assertJson(['checkout_url'=>$order['checkout_url']]);
        $this->postJson('/api/sandbox/deposit',$this->payload(['integration_mode'=>'h2h']),$this->authHeaders())->assertStatus(409);
        $page=$this->get($this->path($order))->assertOk()->assertSee('TEST ONLY')->assertSee('12.5')->assertDontSee('sandbox-token-1')->assertHeader('Referrer-Policy','no-referrer');
        $this->assertStringContainsString('no-store',$page->headers->get('Cache-Control'));
        $this->assertStringContainsString('frame-ancestors',$page->headers->get('Content-Security-Policy'));
        $status=$this->getJson($this->path($order).'/status')->assertOk()->assertExactJson([
            'sandbox'=>true,'currency'=>'USDT (trc20)','network'=>'tron','requested_amount'=>'12.5',
            'received_amount'=>'0','remaining_amount'=>'12.5','payment_status'=>'pending',
        ]);
        $this->assertEmpty($status->headers->getCookies());
        $this->postJson($this->path($order),['received_amount'=>'12.50'])->assertStatus(405);
        $this->assertSame(0,DB::table('merchant_sandbox_callback_outbox')->count());
        Http::assertNothingSent();
    }

    public function test_partial_exact_replay_and_terminal_callback_are_atomic(): void
    {
        $order=$this->createOrder();
        $this->simulate($order,'5.25')->assertOk()->assertJson(['status'=>'created','payment_status'=>'partially_paid','remaining_amount'=>'7.25']);
        $this->simulate($order,'5.250000')->assertOk();
        $this->simulate($order,'4')->assertStatus(409);
        $this->assertSame(0,DB::table('merchant_sandbox_callback_outbox')->count());
        $this->getJson($this->path($order).'/status')->assertOk()->assertJson(['received_amount'=>'5.25']);
        $this->simulate($order,'12.50')->assertOk()->assertJson(['status'=>'successful','payment_status'=>'paid','remaining_amount'=>'0']);
        $this->simulate($order,'12.5')->assertOk();
        $this->simulate($order,'13')->assertStatus(409);
        $this->postJson($this->operation($order).'/confirm',[],$this->authHeaders())->assertOk();
        $this->assertSame(1,DB::table('merchant_sandbox_callback_outbox')->count());
        $event=json_decode(DB::table('merchant_sandbox_callback_outbox')->value('payload'),true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('sandbox.deposit.successful',$event['event']);
        $this->assertSame('12.5',$event['received_amount']);
        $this->assertSame('paid',$event['payment_status']);
        $this->assertTrue($event['sandbox']);
        $this->assertNull($event['txHash']);
        $this->assertArrayNotHasKey('checkout_url',$event);
        Http::assertNothingSent();
    }

    public function test_overpay_and_cancel_are_separate_test_orders(): void
    {
        $order=$this->createOrder();
        $this->simulate($order,'15.125')->assertOk()->assertJson(['payment_status'=>'overpaid','received_amount'=>'15.125','remaining_amount'=>'0']);
        $this->getJson($this->path($order).'/status')->assertOk()->assertJson(['payment_status'=>'overpaid']);
        $cancel=$this->createOrder(['transaction_id'=>'sandbox-002']);
        $this->assertNotSame($order['checkout_url'],$cancel['checkout_url']);
        $this->simulate($cancel,'1')->assertOk();
        $this->postJson($this->operation($cancel).'/cancel',[],$this->authHeaders())->assertOk()->assertJson(['payment_status'=>'cancelled','received_amount'=>'1']);
        $this->simulate($cancel,'12.5')->assertStatus(409);
        $this->assertSame(2,DB::table('merchant_sandbox_callback_outbox')->count());
        Http::assertNothingSent();
    }

    public function test_invalid_amount_and_cross_merchant_access_rejected(): void
    {
        $order=$this->createOrder();
        foreach (['0','-1','1e2','1.1234567','100000000'] as $amount)
            $this->simulate($order,$amount)->assertStatus(422);
        $this->postJson($this->operation($order).'/simulate',['received_amount'=>1.25],$this->authHeaders())->assertStatus(422);
        $this->simulate($order,'12.5',2)->assertNotFound();
        $this->simulate($order,'12.5',3)->assertForbidden();
        $this->getJson($this->operation($order),$this->authHeaders(2))->assertNotFound();
        $this->postJson($this->operation($order).'/simulate',['received_amount'=>'12.5'])->assertUnauthorized();
        $this->getJson($this->path($order).'/status')->assertOk()->assertJson(['received_amount'=>'0']);
        $this->assertSame(0,DB::table('merchant_sandbox_callback_outbox')->count());
    }

    public function test_wrong_capability_expiry_and_blocked_merchant(): void
    {
        $order=$this->createOrder();
        $this->get('/sandbox-pay/'.$order['operation_id'].'/'.str_repeat('f',64))->assertNotFound();
        DB::table('merchants')->where('id',1)->update(['status'=>3]);
        $this->get($this->path($order))->assertNotFound();
        DB::table('merchants')->where('id',1)->update(['status'=>1]);
        DB::table('merchant_sandbox_transactions')->where('id',$order['operation_id'])->update(['created_at'=>now()->subHours(2)]);
        $this->get($this->path($order))->assertNotFound();
        $this->getJson($this->operation($order),$this->authHeaders())->assertOk()->assertJson(['checkout_url'=>null,'payment_status'=>'pending']);
        $this->simulate($order,'12.5')->assertOk()->assertJson(['payment_status'=>'paid','checkout_url'=>null]);
    }

    public function test_disabled_or_unsafe_base_does_not_create_new_redirect_order(): void
    {
        config(['merchant_sandbox_checkout.enabled'=>false]);
        $this->postJson('/api/sandbox/deposit',$this->payload(),$this->authHeaders())->assertStatus(503);
        config(['merchant_sandbox_checkout.enabled'=>true,'merchant_sandbox_checkout.base_url'=>'http://sandbox.example.com']);
        $this->postJson('/api/sandbox/deposit',$this->payload(),$this->authHeaders())->assertStatus(503);
        $this->assertSame(0,DB::table('merchant_sandbox_transactions')->count());
        config(['merchant_sandbox_checkout.base_url'=>'http://localhost/crypto.zaya/public']);
        $order=$this->createOrder();
        $this->assertStringStartsWith('http://localhost/crypto.zaya/public/sandbox-pay/',$order['checkout_url']);
        config(['merchant_sandbox_checkout.enabled'=>false]);
        $this->simulate($order,'12.5')->assertStatus(503);
        $this->get('/sandbox-pay/'.$order['operation_id'].'/'.basename($order['checkout_url']))->assertNotFound();
    }

    public function test_h2h_compatibility_and_withdrawal_cannot_use_redirect(): void
    {
        $order=$this->createOrder(['integration_mode'=>'h2h']);
        $this->assertArrayNotHasKey('checkout_url',$order);
        $this->simulate($order,'12.5')->assertStatus(422);
        $this->postJson($this->operation($order).'/confirm',[],$this->authHeaders())->assertOk()->assertJson(['status'=>'successful']);
        $this->postJson('/api/sandbox/withdraw',$this->payload(['transaction_id'=>'withdraw-test','currency'=>'ETH','address'=>'0x'.str_repeat('a',40)]),$this->authHeaders())->assertStatus(422);
        $this->assertSame(1,DB::table('merchant_sandbox_transactions')->count());
        Http::assertNothingSent();
    }

    public function test_eth_eight_decimal_precision_and_confirm_after_partial(): void
    {
        $order=$this->createOrder(['currency'=>'ETH','amount'=>'0.00000003']);
        $this->simulate($order,'0.00000001')->assertOk()->assertJson(['received_amount'=>'0.00000001','remaining_amount'=>'0.00000002']);
        $this->postJson($this->operation($order).'/confirm',[],$this->authHeaders())->assertOk()->assertJson(['payment_status'=>'paid','received_amount'=>'0.00000003']);
        Http::assertNothingSent();
    }

    public function test_sandbox_rechecks_revoked_bearer_before_read_create_or_transition(): void
    {
        $order=$this->createOrder();
        $stale=\App\Models\Merchant::findOrFail(1);
        DB::table('merchants')->where('id',1)->update(['token'=>hash('sha256','rotated')]);
        $api=app(\App\Http\Controllers\Api\MerchantSandboxController::class);
        $request=\Illuminate\Http\Request::create('/','POST',[],[],[],['CONTENT_TYPE'=>'application/json'],
            json_encode($this->payload(['transaction_id'=>'second-order']),JSON_THROW_ON_ERROR));
        $request->attributes->set('merchant',$stale);
        foreach ([fn()=>$api->show($request,$order['operation_id']),
                  fn()=>$api->deposit($request),fn()=>$api->confirm($request,$order['operation_id'])] as $action) {
            try { $action(); $this->fail('Stale credential accepted.'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403,$e->getStatusCode()); }
        }
        $this->assertSame(1,DB::table('merchant_sandbox_transactions')->count());
        $this->assertSame('created',DB::table('merchant_sandbox_transactions')->value('status'));
        $this->assertSame(0,DB::table('merchant_sandbox_callback_outbox')->count());
        $this->getJson($this->operation($order),['Authorization'=>'Bearer rotated'])->assertOk();
        Http::assertNothingSent();
    }

    public function test_cabinet_sandbox_rechecks_membership_without_requiring_api_token(): void
    {
        Schema::create('merchant_user',function(Blueprint $t){$t->id();$t->unsignedBigInteger('merchant_id');$t->unsignedBigInteger('user_id');});
        DB::table('merchant_user')->insert(['merchant_id'=>1,'user_id'=>10]);
        $identity=\App\Models\Merchant::findOrFail(1);
        $request=\Illuminate\Http\Request::create('/','POST',[],[],[],['CONTENT_TYPE'=>'application/json'],
            json_encode($this->payload(),JSON_THROW_ON_ERROR));
        $request->attributes->set('merchant',$identity);
        $request->attributes->set('sandbox_cabinet_user_id',10);
        DB::table('merchants')->where('id',1)->update(['token'=>null]);
        $api=app(\App\Http\Controllers\Api\MerchantSandboxController::class);
        $result=$api->deposit($request);
        $this->assertSame(201,$result->getStatusCode());
        $id=$result->getData(true)['operation_id'];
        DB::table('merchant_user')->delete();
        try { $api->confirm($request,$id); $this->fail('Removed member accepted.'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403,$e->getStatusCode()); }
        $this->assertSame('created',DB::table('merchant_sandbox_transactions')->value('status'));
        $this->assertSame(0,DB::table('merchant_sandbox_callback_outbox')->count());
        Http::assertNothingSent();
    }
}
