<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\User;
use App\Services\Security\SecurityQuestionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class MerchantCabinetIntegrationTest extends TestCase
{
    private string $previousConnection;
    private const PASSWORD='local-test-password';
    private const LEGACY='legacy-api-test-secret';

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite required');
        $this->previousConnection=DB::getDefaultConnection();
        config(['database.connections.cz_integration_memory'=>[
            'driver'=>'sqlite','database'=>':memory:','prefix'=>'','foreign_key_constraints'=>true,
        ],'cache.default'=>'array','session.driver'=>'array',
            'app.key'=>'base64:'.base64_encode(str_repeat('R',32)),
            'merchant_callbacks.enabled'=>false,
            'merchant_callbacks.destinations'=>[1=>['url'=>'https://approved.example.com/callback','secret'=>str_repeat('a',64)]],
        ]);
        DB::purge('cz_integration_memory');
        DB::setDefaultConnection('cz_integration_memory');
        $this->assertSame(':memory:',DB::connection()->getDatabaseName());
        $this->assertSame('sqlite',DB::connection()->getDriverName());
        Http::fake();
        Http::preventStrayRequests();
        Schema::create('merchants',function(Blueprint $t){
            $t->id();$t->string('name');$t->integer('status');$t->string('token')->nullable();$t->string('cburl')->nullable();$t->timestamps();
        });
        Schema::create('merchant_user',function(Blueprint $t){
            $t->id();$t->unsignedBigInteger('merchant_id');$t->unsignedBigInteger('user_id');$t->timestamps();
        });
        (require database_path('migrations/2026_12_27_180000_create_merchant_integration_settings.php'))->up();
        foreach ([1,2,3,4,5] as $i) DB::table('merchants')->insert(['id'=>$i,'name'=>'Merchant '.$i,
            'status'=>match($i){3=>3,4=>1,5=>4,default=>2},'token'=>$i===1?hash('sha256',self::LEGACY):null]);
        foreach ([1,3,4,5] as $i) DB::table('merchant_user')->insert(['merchant_id'=>$i,'user_id'=>10]);
        DB::table('merchant_user')->insert(['merchant_id'=>2,'user_id'=>20]);
        $user=new User(['name'=>'Cabinet owner','email'=>'cabinet@example.test','password'=>Hash::make(self::PASSWORD)]);
        $user->id=10;
        $user->setRelation('roles',collect());
        $this->actingAs($user,'web')->withSession(['security_verified_user_id'=>10]);
        $security=\Mockery::mock(SecurityQuestionService::class);
        $security->shouldReceive('isConfigured')->andReturn(true);
        $this->app->instance(SecurityQuestionService::class,$security);
    }

    protected function tearDown(): void
    {
        if (isset($this->previousConnection)) {
            DB::purge('cz_integration_memory');
            DB::setDefaultConnection($this->previousConnection);
        }
        parent::tearDown();
    }

    private function path(int $merchant,string $action): string
    {
        return '/my-merchants/'.$merchant.'/token/'.$action;
    }

    private function credential(int $id): string
    {
        return json_decode(Crypt::decryptString(DB::table('merchant_integration_settings')->where('merchant_id',$id)->value('encrypted_token')),true)['token'];
    }

    public function test_legacy_token_is_not_recoverable_without_rotation_and_no_get_secret_route(): void
    {
        $this->post($this->path(1,'reveal'),['password'=>self::PASSWORD])->assertStatus(409);
        $this->post($this->path(1,'download'),['password'=>self::PASSWORD])->assertStatus(409);
        $this->post($this->path(1,'issue'),['password'=>self::PASSWORD,'expected_revision'=>'legacy'])->assertStatus(409);
        $this->get($this->path(1,'reveal'))->assertStatus(405);
        $this->assertSame(hash('sha256',self::LEGACY),DB::table('merchants')->where('id',1)->value('token'));
        $this->assertSame(0,DB::table('merchant_integration_settings')->count());
        $this->getJson('/api/check',['Authorization'=>'Bearer '.self::LEGACY])->assertOk();
    }

    public function test_rotation_encrypts_new_token_and_revokes_old_without_affecting_api_contract(): void
    {
        $response=$this->post($this->path(1,'issue'),['password'=>self::PASSWORD,'confirm_replace'=>'1','expected_revision'=>'legacy'])->assertOk();
        $token=$this->credential(1);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$token);
        $response->assertSee($token)->assertDontSee('cdn.jsdelivr.net');
        $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
        $this->assertStringContainsString("default-src 'none'",$response->headers->get('Content-Security-Policy'));
        $this->assertSame(hash('sha256',$token),DB::table('merchants')->where('id',1)->value('token'));
        $this->assertStringNotContainsString($token,DB::table('merchant_integration_settings')->where('merchant_id',1)->value('encrypted_token'));
        $this->assertArrayNotHasKey('token',Merchant::findOrFail(1)->toArray());
        $this->getJson('/api/check',['Authorization'=>'Bearer '.self::LEGACY])->assertUnauthorized();
        $this->getJson('/api/check',['Authorization'=>'Bearer '.$token])->assertOk();
        $response->assertSessionMissing('_old_input');
        Http::assertNothingSent();
    }

    public function test_reveal_and_download_same_token_require_password_and_never_rotate(): void
    {
        $this->post($this->path(4,'issue'),['password'=>self::PASSWORD,'expected_revision'=>'none'])->assertOk();
        $token=$this->credential(4);
        $this->post($this->path(4,'reveal'),['password'=>'wrong'])->assertForbidden();
        $this->post($this->path(4,'download'),[])->assertForbidden();
        $this->post($this->path(4,'reveal'),['password'=>self::PASSWORD])->assertOk()->assertSee($token);
        $response=$this->post($this->path(4,'download'),['password'=>self::PASSWORD])->assertOk()->assertDownload('merchant-4-api-token.txt');
        $this->assertSame($token."\n",$response->getContent());
        $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
        $this->assertSame($token,$this->credential(4));
    }

    public function test_other_merchant_blocked_deleted_and_wrong_password_are_refused(): void
    {
        foreach ([2=>404,3=>403,5=>403] as $id=>$status)
            $this->post($this->path($id,'issue'),['password'=>self::PASSWORD])->assertStatus($status);
        $this->post($this->path(1,'issue'),['password'=>'wrong','confirm_replace'=>'1'])->assertForbidden();
        $this->get('/my-merchants/2/integration')->assertNotFound();
        $this->assertSame(0,DB::table('merchant_integration_settings')->count());
    }

    public function test_encrypted_copy_cannot_be_substituted_or_returned_after_hash_changes(): void
    {
        $this->post($this->path(1,'issue'),['password'=>self::PASSWORD,'confirm_replace'=>'1','expected_revision'=>'legacy'])->assertOk();
        $this->post($this->path(4,'issue'),['password'=>self::PASSWORD,'expected_revision'=>'none'])->assertOk();
        $cipher=DB::table('merchant_integration_settings')->where('merchant_id',1)->value('encrypted_token');
        $token=$this->credential(1);
        DB::table('merchant_integration_settings')->where('merchant_id',4)->update(['encrypted_token'=>$cipher]);
        DB::table('merchants')->where('id',4)->update(['token'=>hash('sha256',$token)]);
        $this->post($this->path(4,'reveal'),['password'=>self::PASSWORD])->assertStatus(409)->assertDontSee($token);
        DB::table('merchants')->where('id',1)->update(['token'=>hash('sha256','independent-change')]);
        $this->post($this->path(1,'reveal'),['password'=>self::PASSWORD])->assertStatus(409)->assertDontSee($token);
    }

    public function test_integration_preferences_save_without_enabling_payment_or_callback(): void
    {
        $this->post($this->path(1,'issue'),['password'=>self::PASSWORD,'confirm_replace'=>'1','expected_revision'=>'legacy'])->assertOk();
        $token=$this->credential(1);
        $this->post('/my-merchants/1/integration',['password'=>self::PASSWORD,'integration_mode'=>'redirect',
            'payment_wallets'=>['tronlink','metamask'],'requested_callback_url'=>'https://requested.example.com/pay'])
            ->assertRedirect('/my-merchants/1/integration')->assertSessionMissing('_old_input');
        $row=DB::table('merchant_integration_settings')->where('merchant_id',1)->first();
        $this->assertSame('redirect',$row->integration_mode);
        $this->assertSame(['tronlink','metamask'],json_decode($row->payment_wallets,true));
        $this->assertSame('https://requested.example.com/pay',$row->requested_callback_url);
        $this->assertSame($token,$this->credential(1));
        $this->assertNull(DB::table('merchants')->where('id',1)->value('cburl'));
        $this->assertSame('https://approved.example.com/callback',config('merchant_callbacks.destinations.1.url'));
        Http::assertNothingSent();
    }

    public function test_invalid_callback_and_wallet_list_are_rejected_without_flashing_password(): void
    {
        $url='/my-merchants/1/integration';
        $base=['password'=>self::PASSWORD,'integration_mode'=>'h2h'];
        $this->post($url,$base+['requested_callback_url'=>'http://127.0.0.1/private'])->assertStatus(422);
        $this->post($url,$base+['payment_wallets'=>['arbitrary']])->assertRedirect()->assertSessionHasErrors()->assertSessionMissing('_old_input');
        $this->post($url,$base+['payment_wallets'=>['tronlink','tronlink']])->assertRedirect()->assertSessionHasErrors()->assertSessionMissing('_old_input');
        $this->post('/my-merchants/2/integration',$base)->assertNotFound();
        $this->assertSame(0,DB::table('merchant_integration_settings')->count());
    }

    public function test_list_and_integration_page_render_without_credentials(): void
    {
        $this->post($this->path(1,'issue'),['password'=>self::PASSWORD,'confirm_replace'=>'1','expected_revision'=>'legacy'])->assertOk();
        $token=$this->credential(1);
        $hash=hash('sha256',$token);
        $cipher=DB::table('merchant_integration_settings')->where('merchant_id',1)->value('encrypted_token');
        $this->get('/my-merchants')->assertOk()->assertSee('Merchant 1')->assertDontSee('Merchant 2')->assertDontSee($token)->assertDontSee($hash);
        $this->get('/my-merchants/1/integration')->assertOk()->assertSee('Download TXT')->assertSee('Wallet preferences')
            ->assertDontSee($token)->assertDontSee($hash)->assertDontSee($cipher);
    }

    public function test_double_rotation_with_stale_form_cannot_invalidate_new_credential(): void
    {
        $request=['password'=>self::PASSWORD,'confirm_replace'=>'1','expected_revision'=>'legacy'];
        $this->post($this->path(1,'issue'),$request)->assertOk();
        $token=$this->credential(1);
        $this->post($this->path(1,'issue'),$request)->assertStatus(409);
        $this->assertSame($token,$this->credential(1));
        $this->getJson('/api/check',['Authorization'=>'Bearer '.$token])->assertOk();
    }

    public function test_password_is_not_a_substitute_for_verified_cabinet_session(): void
    {
        $this->withSession(['security_verified_user_id'=>20])->post($this->path(1,'issue'),
            ['password'=>self::PASSWORD,'confirm_replace'=>'1','expected_revision'=>'legacy'])->assertRedirect('/');
        $this->assertSame(0,DB::table('merchant_integration_settings')->count());
    }

    public function test_duplicate_and_empty_bearer_tokens_fail_closed(): void
    {
        $digest=hash('sha256',self::LEGACY);
        DB::table('merchants')->where('id',2)->update(['token'=>$digest]);
        $this->getJson('/api/check',['Authorization'=>'Bearer '.self::LEGACY])->assertUnauthorized();
        DB::table('merchants')->where('id',2)->update(['token'=>hash('sha256','')]);
        $this->getJson('/api/check',['Authorization'=>'Bearer '])->assertUnauthorized();
        $response=$this->getJson('/api/check',['Authorization'=>'Bearer '.self::LEGACY])->assertOk();
        $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
        Http::assertNothingSent();
    }
}
