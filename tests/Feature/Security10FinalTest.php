<?php

namespace Tests\Feature;

use App\Services\Operations\FinancialHistory;
use App\Services\Operations\SandboxCallbackSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class Security10FinalTest extends TestCase
{
    private string $previousConnection;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('pdo_sqlite is required');
        $this->previousConnection=DB::getDefaultConnection();
        config([
            'database.connections.cz_final_memory'=>[
                'driver'=>'sqlite','database'=>':memory:','prefix'=>'','foreign_key_constraints'=>true,
            ],
            'cache.default'=>'array','session.driver'=>'array',
            'app.key'=>'base64:'.base64_encode(str_repeat('T',32)),
            'sandbox_callbacks.enabled'=>false,
            'sandbox_callbacks.destinations'=>[],
            'sandbox_callbacks.approved_urls'=>[],
            'merchant_callbacks.destinations'=>[],
        ]);
        DB::purge('cz_final_memory');
        DB::setDefaultConnection('cz_final_memory');
        // Explicit guard: never create test fixtures in the user's MySQL database.
        $this->assertSame(':memory:',DB::connection()->getDatabaseName());
        $this->assertSame('sqlite',DB::connection()->getDriverName());
        Http::fake();
        Http::preventStrayRequests();
        Schema::create('merchants',function(Blueprint $t){
            $t->id();$t->string('name');$t->integer('status');$t->string('token');$t->string('cburl')->nullable();$t->timestamps();
        });
        Schema::create('sandbox_callback_settings',function(Blueprint $t){
            $t->unsignedBigInteger('merchant_id')->primary();$t->string('url');$t->text('encrypted_secret');$t->timestamps();
        });
        Schema::create('wallets',function(Blueprint $t){
            $t->id();$t->unsignedBigInteger('user_id');$t->string('network');$t->string('number');$t->string('label')->nullable();
        });
        Schema::create('currencies',function(Blueprint $t){$t->id();$t->string('name');});
        Schema::create('transactions',function(Blueprint $t){
            $t->id();$t->string('network');$t->string('wallet_from');$t->string('wallet_to');$t->string('sum');$t->unsignedBigInteger('currency_id');$t->timestamps();
        });
        Schema::create('outgoing_transfer_attempts',function(Blueprint $t){
            $t->uuid('id')->primary();$t->unsignedBigInteger('user_id')->nullable();$t->unsignedBigInteger('merchant_id')->nullable();
            $t->string('source');$t->string('wallet_type');$t->unsignedBigInteger('wallet_id');$t->string('network');$t->string('asset');
            $t->string('status');$t->string('sender');$t->string('recipient');$t->string('amount');$t->string('tx_hash')->nullable();$t->timestamps();
        });
        Schema::create('incoming_transfer_events',function(Blueprint $t){
            $t->id();$t->string('network');$t->string('asset');$t->string('status');$t->string('sender');$t->string('recipient');$t->string('amount_units');$t->integer('decimals');$t->string('tx_hash');$t->string('event_key');$t->timestamps();
        });
        Schema::create('incoming_transfer_credits',function(Blueprint $t){
            $t->id();$t->unsignedBigInteger('incoming_transfer_event_id');$t->unsignedBigInteger('user_id')->nullable();$t->unsignedBigInteger('wallet_id');$t->string('wallet_type');
        });
        // Use the real Sandbox migrations against the isolated connection.
        foreach ([
            '2026_12_16_020000_create_merchant_sandbox_transactions_table.php',
            '2026_12_16_030000_create_merchant_sandbox_callback_outbox_table.php',
        ] as $file) (require database_path('migrations/'.$file))->up();
        foreach ([1,2,3] as $i) DB::table('merchants')->insert(['id'=>$i,'name'=>'Test '.$i,'status'=>$i===3?3:2,'token'=>hash('sha256','test-token-'.$i)]);
    }

    protected function tearDown(): void
    {
        if (isset($this->previousConnection)) {
            DB::purge('cz_final_memory');
            DB::setDefaultConnection($this->previousConnection);
        }
        parent::tearDown();
    }

    public function test_history_is_scoped_and_legacy_tron_is_case_sensitive(): void
    {
        $tron='TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
        $other='T'.str_repeat('a',33);
        $eth='0x'.str_repeat('ab',20);
        DB::table('wallets')->insert([
            ['id'=>1,'user_id'=>1,'network'=>'tron','number'=>$tron],
            ['id'=>2,'user_id'=>2,'network'=>'tron','number'=>$other],
            ['id'=>3,'user_id'=>1,'network'=>'ethereum','number'=>$eth],
        ]);
        DB::table('currencies')->insert(['id'=>1,'name'=>'USDT (trc20)']);
        $base=['network'=>'tron','wallet_to'=>$other,'sum'=>'1','currency_id'=>1,'created_at'=>'2026-12-17 14:30:00'];
        foreach ([$tron,strtolower($tron),$other] as $i=>$sender)
            DB::table('transactions')->insert($base+['id'=>$i+1,'wallet_from'=>$sender]);
        DB::table('transactions')->insert(['id'=>4,'network'=>'ethereum','wallet_from'=>'0x'.strtoupper(substr($eth,2)),'wallet_to'=>'0x'.str_repeat('cd',20),'sum'=>'1','currency_id'=>1,'created_at'=>'2026-12-18 00:00:00']);
        $history=app(FinancialHistory::class);
        $this->assertSame([4,1],$history->query(1,false,['kind'=>'legacy'])->pluck('t.id')->all());
        $this->assertSame([1],$history->query(1,false,['kind'=>'legacy','date_to'=>'2026-12-17'])->pluck('t.id')->all());
        $this->assertSame([1],$history->query(1,false,['kind'=>'legacy','wallet'=>1])->pluck('t.id')->all());

        $event=['network'=>'tron','asset'=>'USDT','status'=>'credited','sender'=>$other,'recipient'=>$tron,'amount_units'=>'1','decimals'=>6,'tx_hash'=>str_repeat('a',64),'event_key'=>'log:0'];
        foreach ([1,2,3] as $i) DB::table('incoming_transfer_events')->insert($event+['id'=>$i]);
        DB::table('incoming_transfer_credits')->insert([
            ['incoming_transfer_event_id'=>1,'user_id'=>1,'wallet_id'=>1,'wallet_type'=>'manual'],
            ['incoming_transfer_event_id'=>2,'user_id'=>2,'wallet_id'=>2,'wallet_type'=>'manual'],
        ]);
        $this->assertSame([1],$history->query(1,false,['kind'=>'incoming'])->pluck('e.id')->all());
        $this->assertCount(3,$history->query(1,true,['kind'=>'incoming'])->get());
    }

    public function test_internal_incoming_history_is_read_only_exact_and_deduplicated(): void
    {
        $from='0x'.str_repeat('ab',20);
        $to='0x'.str_repeat('cd',20);
        $other='0x'.str_repeat('ef',20);
        $tronFrom='TTD9jq9wYZevSo6gHfXAvpHFVi3qFHsy2L';
        $tronTo='TLjCNWCDT5eP5de14tco1WgHs66BNqDLVQ';
        DB::table('wallets')->insert([
            ['id'=>11,'user_id'=>1,'network'=>'ethereum','number'=>$from],
            ['id'=>12,'user_id'=>1,'network'=>'ethereum','number'=>$to],
            ['id'=>13,'user_id'=>2,'network'=>'ethereum','number'=>$other],
            ['id'=>14,'user_id'=>1,'network'=>'tron','number'=>$tronFrom],
            ['id'=>15,'user_id'=>1,'network'=>'tron','number'=>$tronTo],
        ]);
        $base=[
            'user_id'=>1,'source'=>'manual','wallet_type'=>'wallet','wallet_id'=>11,
            'network'=>'ethereum','asset'=>'ETH','status'=>'confirmed',
            'sender'=>'0x'.strtoupper(substr($from,2)),
            'recipient'=>'0x'.strtoupper(substr($to,2)),
            'amount'=>'0.000000000000000001','created_at'=>'2026-12-18 12:00:00',
        ];
        $attempt = function (int $number, array $overrides = []) use ($base): string {
            $id=sprintf('f0000000-0000-4000-8000-%012d',$number);
            DB::table('outgoing_transfer_attempts')->insert(array_replace($base,[
                'id'=>$id,'tx_hash'=>'0x'.str_pad(dechex($number),64,'0',STR_PAD_LEFT),
            ],$overrides));
            return $id;
        };
        $ethId=$attempt(1);
        $attempt(2,['status'=>'submitted']);
        $attempt(3,['status'=>'failed']);
        $attempt(4,['recipient'=>$other]); // External receiver; requires the incoming scanner.
        $trxId=$attempt(5,[
            'network'=>'tron','asset'=>'TRX','wallet_id'=>14,'sender'=>$tronFrom,
            'recipient'=>$tronTo,'amount'=>'1.000000000000000000','tx_hash'=>str_repeat('5',64),
        ]);
        $attempt(6,[
            'network'=>'tron','asset'=>'TRX','wallet_id'=>14,'sender'=>$tronFrom,
            'recipient'=>strtolower($tronTo),'amount'=>'1','tx_hash'=>str_repeat('6',64),
        ]);
        $attempt(7,['source'=>'merchant_api','wallet_type'=>'merchant_wallet']);
        $attempt(8,['user_id'=>2,'wallet_id'=>13,'sender'=>$other]);
        $tokenId=$attempt(9,['asset'=>'USDT','amount'=>'123456789012345678.123456000000000000']);
        $attempt(10,['tx_hash'=>null]);
        $history=app(FinancialHistory::class);
        $incoming=fn (array $filters=[]) => $history->query(1,false,['kind'=>'incoming']+$filters);
        $this->assertEqualsCanonicalizing([$ethId,$trxId,$tokenId],$incoming()->pluck('id')->all());
        $this->assertSame([$trxId],$incoming(['network'=>'tron','wallet'=>15])->pluck('id')->all());
        $this->assertCount(0,$incoming(['wallet'=>14])->get());
        $this->assertCount(0,$incoming(['status'=>'credited'])->get());
        $this->assertCount(0,$incoming(['date_to'=>'2026-12-17'])->get());
        $this->assertSame([$trxId],$incoming(['recipient'=>$tronTo])->pluck('id')->all());
        $this->assertCount(0,$incoming(['recipient'=>strtolower($tronTo)])->get());
        $this->assertCount(0,$history->query(2,false,['kind'=>'incoming'])->get());
        $this->assertCount(0,$history->query(1,true,['kind'=>'incoming'])->get());
        $this->assertSame(3,$incoming()->paginate(2)->total());
        $this->assertSame(0,DB::table('incoming_transfer_events')->count());
        $this->assertSame(0,DB::table('incoming_transfer_credits')->count());

        $event = [
            'id'=>101,'network'=>'ethereum','asset'=>'ETH','status'=>'observed',
            'sender'=>$from,'recipient'=>$to,'amount_units'=>'1','decimals'=>18,
            'tx_hash'=>str_pad('1',64,'0',STR_PAD_LEFT),'event_key'=>'native:0',
            'created_at'=>'2026-12-18 12:01:00',
        ];
        DB::table('incoming_transfer_events')->insert($event);
        // Observations are not a credit and must not hide a confirmed transfer.
        $this->assertSame('internal',$incoming(['asset'=>'ETH'])->first()->origin);
        DB::table('incoming_transfer_events')->where('id',101)->update(['status'=>'credited']);
        DB::table('incoming_transfer_credits')->insert([
            'incoming_transfer_event_id'=>101,'user_id'=>1,'wallet_id'=>12,'wallet_type'=>'manual',
        ]);
        $this->assertSame('event',$incoming(['asset'=>'ETH'])->first()->origin);
        $this->assertCount(1,$incoming(['asset'=>'ETH'])->get());
        $this->assertCount(1,$incoming(['status'=>'credited'])->get());
        $this->assertCount(1,$history->query(1,true,['kind'=>'incoming'])->get());

        // A different token amount in the same transaction is not the same event.
        $tokenEvent=array_replace($event,[
            'id'=>102,'asset'=>'USDT','status'=>'credited','decimals'=>6,
            'amount_units'=>'123456789012345678123455',
            'tx_hash'=>str_pad('9',64,'0',STR_PAD_LEFT),'event_key'=>'log:0',
        ]);
        DB::table('incoming_transfer_events')->insert($tokenEvent);
        DB::table('incoming_transfer_credits')->insert([
            'incoming_transfer_event_id'=>102,'user_id'=>1,'wallet_id'=>12,'wallet_type'=>'manual',
        ]);
        $this->assertCount(2,$incoming(['asset'=>'USDT'])->get());
        DB::table('incoming_transfer_events')->where('id',102)->update([
            'amount_units'=>'123456789012345678123456',
        ]);
        $this->assertCount(1,$incoming(['asset'=>'USDT'])->get());
        $this->assertSame('event',$incoming(['asset'=>'USDT'])->first()->origin);

        // A same-address duplicate with ambiguous ownership must not create
        // another virtual record or be disclosed as an internal transfer.
        DB::table('wallets')->insert(['id'=>16,'user_id'=>2,'network'=>'tron','number'=>$tronTo]);
        $this->assertCount(0,$incoming(['network'=>'tron'])->get());
        $this->assertSame(10,DB::table('outgoing_transfer_attempts')->count());
        $this->assertSame(2,DB::table('incoming_transfer_events')->count());
        $this->assertSame(2,DB::table('incoming_transfer_credits')->count());
        Http::assertNothingSent();
    }

    public function test_transaction_history_pages_render_and_paginate(): void
    {
        // Only this test bypasses the security-question session middleware.
        // Authenticated user and all financial records are in-memory fixtures.
        // Do not let the exception renderer mask a Blade compilation error.
        $this->withoutExceptionHandling();
        $this->withoutMiddleware(\App\Http\Middleware\CabinetMiddleware::class);
        $user = new \App\Models\User(['name'=>'History test','email'=>'history@example.test']);
        $user->id = 1;
        $user->setRelation('roles', collect());
        $this->actingAs($user, 'web');

        $from = '0x'.str_repeat('ab',20);
        $to = '0x'.str_repeat('cd',20);
        DB::table('wallets')->insert([
            ['id'=>11,'user_id'=>1,'network'=>'ethereum','number'=>$from,'label'=>'Source wallet'],
            ['id'=>12,'user_id'=>1,'network'=>'ethereum','number'=>$to,'label'=>'Receiving wallet'],
        ]);
        DB::table('currencies')->insert(['id'=>1,'name'=>'ETH']);
        for ($i=1; $i<=26; $i++) {
            DB::table('outgoing_transfer_attempts')->insert([
                'id'=>sprintf('f0000000-0000-4000-8000-%012d',$i),
                'user_id'=>1,'source'=>'manual','wallet_type'=>'wallet','wallet_id'=>11,
                'network'=>'ethereum','asset'=>'ETH','status'=>'confirmed','sender'=>$from,'recipient'=>$to,
                'amount'=>'0.000000000000000001','tx_hash'=>'0x'.str_pad(dechex($i),64,'0',STR_PAD_LEFT),
                'created_at'=>'2026-12-18 12:00:00',
            ]);
            DB::table('transactions')->insert([
                'id'=>$i,'network'=>'ethereum','wallet_from'=>$from,'wallet_to'=>$to,
                'sum'=>'1.250000000000000000','currency_id'=>1,'created_at'=>'2026-12-18 12:00:00',
            ]);
        }

        $firstHash='0x'.str_pad('1',64,'0',STR_PAD_LEFT);
        foreach (['outgoing','incoming','legacy'] as $kind) {
            $page = $this->get('/transactions?kind='.$kind)
                ->assertOk()->assertSee('Transactions table')->assertSee('cz-history-pagination')
                ->assertSee('page=2')->assertSee('Receiving wallet');
            $second = $this->get('/transactions?kind='.$kind.'&page=2')
                ->assertOk()->assertSee('Transactions table')->assertSee('cz-history-pagination');
            if ($kind === 'legacy') {
                $page->assertSee('1.25')->assertSee('historical');
            } else {
                $page->assertSee('0.000000000000000001')->assertSee('confirmed');
                $second->assertSee('https://etherscan.io/tx/'.$firstHash);
            }
            if ($kind === 'incoming') $page->assertSee('Own wallet');

            $this->get('/transactions?kind='.$kind.'&network=tron')
                ->assertOk()->assertSee('No matching operations.');
        }
        $this->assertSame(26,DB::table('outgoing_transfer_attempts')->count());
        $this->assertSame(26,DB::table('transactions')->count());
        $this->assertSame(0,DB::table('incoming_transfer_events')->count());
        $this->assertSame(0,DB::table('incoming_transfer_credits')->count());
        Http::assertNothingSent();
    }

    public function test_sandbox_idempotency_ownership_and_callback_isolation(): void
    {
        $header=['Authorization'=>'Bearer test-token-1'];
        $payload=['currency'=>'USDT (trc20)','amount'=>'1.25','user_id'=>1,'transaction_id'=>'test-1'];
        $first=$this->postJson('/api/sandbox/deposit',$payload,$header)->assertCreated()->assertJson(['sandbox'=>true,'status'=>'created','txHash'=>null]);
        $id=$first->json('operation_id');
        $this->postJson('/api/sandbox/deposit',$payload,$header)->assertOk()->assertJson(['operation_id'=>$id]);
        $this->postJson('/api/sandbox/deposit',array_replace($payload,['amount'=>'2']),$header)->assertStatus(409);
        $this->getJson('/api/sandbox/transactions/'.$id,['Authorization'=>'Bearer test-token-2'])->assertNotFound();
        $this->getJson('/api/sandbox/transactions/'.$id,['Authorization'=>'Bearer test-token-3'])->assertForbidden();
        $this->postJson('/api/sandbox/transactions/'.$id.'/confirm',[],$header)->assertOk();
        $this->postJson('/api/sandbox/transactions/'.$id.'/confirm',[],$header)->assertOk();
        $this->postJson('/api/sandbox/transactions/'.$id.'/cancel',[],$header)->assertStatus(409);
        $this->assertSame(1,DB::table('merchant_sandbox_callback_outbox')->count());
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
        $this->assertSame(0,DB::table('incoming_transfer_events')->count());
        $callback=DB::table('merchant_sandbox_callback_outbox')->first();
        $this->assertFalse(app(\App\Services\Operations\SandboxCallbackOutbox::class)->deliver($callback->id));
        $this->assertSame(0,(int)DB::table('merchant_sandbox_callback_outbox')->value('attempts'));
        Http::assertNothingSent();
    }

    public function test_callback_configuration_requires_explicit_approval(): void
    {
        $url='https://test.example.com/hook';
        $secret=str_repeat('a',64);
        DB::table('sandbox_callback_settings')->insert(['merchant_id'=>1,'url'=>$url,'encrypted_secret'=>Crypt::encryptString($secret)]);
        $settings=app(SandboxCallbackSettings::class);
        $this->assertNull($settings->destination(1));
        config(['sandbox_callbacks.approved_urls.1'=>$url]);
        $this->assertSame(['url'=>$url,'secret'=>$secret],$settings->destination(1));
        DB::table('merchants')->where('id',1)->update(['cburl'=>$url]);
        $this->assertNull($settings->destination(1));
        Http::assertNothingSent();
    }

    public function test_merchant_withdrawal_status_cannot_read_other_merchant(): void
    {
        $id='f0000000-0000-4000-8000-000000000001';
        DB::table('outgoing_transfer_attempts')->insert(['id'=>$id,'merchant_id'=>1,'source'=>'merchant_api','wallet_type'=>'merchant_wallet','wallet_id'=>1,'network'=>'tron','asset'=>'USDT','status'=>'unknown','sender'=>'sender','recipient'=>'recipient','amount'=>'1','tx_hash'=>null]);
        $url='/api/withdrawals/'.$id;
        $this->getJson($url,['Authorization'=>'Bearer test-token-1'])->assertOk()->assertJson(['status'=>'unknown','operation_id'=>$id,'txHash'=>null]);
        $this->getJson($url,['Authorization'=>'Bearer test-token-2'])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_live_callback_rejects_wrong_owner_and_corrupt_payload_before_http(): void
    {
        Schema::create('merchant_transactions',function(Blueprint $t){
            $t->id();$t->unsignedBigInteger('merchant_id');$t->integer('type_transactions');
            $t->string('network');$t->string('merchant_system_transaction_id');$t->string('merchant_system_user_id');
        });
        (require database_path('migrations/2026_12_16_000000_create_merchant_callback_outbox_table.php'))->up();
        $outbox=app(\App\Services\Operations\MerchantCallbackOutbox::class);
        config(['merchant_callbacks.enabled'=>true,'merchant_callbacks.destinations'=>[]]);
        foreach ([1,2,3] as $i) {
            DB::table('merchant_transactions')->insert(['id'=>$i,'merchant_id'=>1,'type_transactions'=>1,
                'network'=>'tron','merchant_system_transaction_id'=>'order-'.$i,'merchant_system_user_id'=>'customer']);
            $tx=DB::table('merchant_transactions')->where('id',$i)->first();
            DB::transaction(fn()=>$outbox->enqueue($tx,'deposit.confirmed',str_repeat('a',64),'1','USDT'));
        }
        $rows=DB::table('merchant_callback_outbox')->orderBy('merchant_transaction_id')->get();
        $this->assertTrue(\App\Services\Operations\MerchantCallbackIdentity::live($rows[0]));
        $this->assertFalse($outbox->deliver($rows[0]->id));
        $this->assertSame('retry',DB::table('merchant_callback_outbox')->where('id',$rows[0]->id)->value('status'));
        $this->assertSame(1,(int)DB::table('merchant_callback_outbox')->where('id',$rows[0]->id)->value('attempts'));
        $p=json_decode($rows[1]->payload,true);$p['merchant_id']=2;
        DB::table('merchant_callback_outbox')->where('id',$rows[1]->id)->update(['merchant_id'=>2,'payload'=>json_encode($p)]);
        $p=json_decode($rows[2]->payload,true);$p['merchant_system_transaction_id']=['bad'];
        DB::table('merchant_callback_outbox')->where('id',$rows[2]->id)->update(['payload'=>json_encode($p)]);
        foreach ([$rows[1],$rows[2]] as $row) {
            $before=DB::table('merchant_callback_outbox')->where('id',$row->id)->first();
            $this->assertFalse($outbox->deliver($row->id));
            $after=DB::table('merchant_callback_outbox')->where('id',$row->id)->first();
            $this->assertSame('dead',$after->status);
            $this->assertSame(0,(int)$after->attempts);
            $this->assertSame($before->payload,$after->payload);
        }
        Http::assertNothingSent();
    }

    public function test_sandbox_callback_rejects_wrong_owner_and_live_payload_before_http(): void
    {
        config(['sandbox_callbacks.enabled'=>true,
            'sandbox_callbacks.destinations.1'=>['url'=>'https://one.example.test/hook','secret'=>str_repeat('a',64)],
            'sandbox_callbacks.destinations.2'=>['url'=>'https://two.example.test/hook','secret'=>str_repeat('b',64)]]);
        $header=['Authorization'=>'Bearer test-token-1'];
        $outbox=app(\App\Services\Operations\SandboxCallbackOutbox::class);
        foreach ([1,2] as $i) {
            $id=$this->postJson('/api/sandbox/deposit',['currency'=>'USDT (trc20)','amount'=>'1.25',
                'user_id'=>1,'transaction_id'=>'callback-'.$i],$header)->assertCreated()->json('operation_id');
            $this->postJson('/api/sandbox/transactions/'.$id.'/confirm',[],$header)->assertOk();
            $row=DB::table('merchant_sandbox_callback_outbox')->where('sandbox_transaction_id',$id)->first();
            $this->assertTrue(\App\Services\Operations\MerchantCallbackIdentity::sandbox($row));
            if ($i===1) {
                DB::table('merchant_sandbox_callback_outbox')->where('id',$row->id)->update(['merchant_id'=>2]);
            } else {
                $p=json_decode($row->payload,true);$p['sandbox']=false;
                DB::table('merchant_sandbox_callback_outbox')->where('id',$row->id)->update(['payload'=>json_encode($p)]);
            }
            $before=DB::table('merchant_sandbox_callback_outbox')->where('id',$row->id)->first();
            $this->assertFalse($outbox->deliver($row->id));
            $after=DB::table('merchant_sandbox_callback_outbox')->where('id',$row->id)->first();
            $this->assertSame('dead',$after->status);
            $this->assertSame(0,(int)$after->attempts);
            $this->assertSame($before->payload,$after->payload);
        }
        Http::assertNothingSent();
    }
}
