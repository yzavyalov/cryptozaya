<?php
namespace Tests\Feature;

use App\Services\ColdWallet\{ColdPaymentGateway,ColdPaymentPolicy,ColdPaymentService};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
use Tests\TestCase;
use RuntimeException;

class ColdPaymentJournalTest extends TestCase
{
    private ColdPaymentGateway $gateway;
    private ColdPaymentPolicy $policy;
    private ColdPaymentService $service;
    private string $sender='0x1111111111111111111111111111111111111111';
    private string $recipient='0x2222222222222222222222222222222222222222';

    protected function setUp(): void {
        parent::setUp();
        config(['database.default'=>'cold_payment_test','database.connections.cold_payment_test'=>[
            'driver'=>'sqlite','database'=>':memory:','prefix'=>'','foreign_key_constraints'=>true
        ],'cold_payment.broadcast_enabled'=>true]);
        DB::purge('cold_payment_test');
        Schema::create('wallets',function(Blueprint $t){
            $t->id();$t->unsignedBigInteger('user_id');$t->string('storage_type');$t->string('network');
            $t->string('number');$t->text('privateKey')->nullable();$t->boolean('is_hidden')->default(false);
        });
        (require database_path('migrations/2026_12_15_200000_create_outgoing_transfer_attempts_table.php'))->up();
        (require database_path('migrations/2026_12_25_150000_create_cold_payment_tickets_table.php'))->up();
        DB::table('wallets')->insert(['id'=>1,'user_id'=>10,'storage_type'=>'cold','network'=>'ethereum',
            'number'=>$this->sender,'privateKey'=>null,'is_hidden'=>false]);
        $this->gateway=new class extends ColdPaymentGateway {
            public int $calls=0;
            public bool $uncertain=false;
            public function prepare(array $intent): array {return ['unsigned'=>'0x0201','feeUnits'=>'100'];}
            public function verify(array $intent,string $unsigned,string $signature): array {
                if ($signature!=='fixture') throw new RuntimeException('Invalid signature.');
                return ['verified'=>true,'hash'=>'0x'.str_repeat('a',64)];
            }
            public function broadcast(array $intent,string $unsigned,string $signature,string $expectedHash): array {
                ++$this->calls;
                if (DB::transactionLevel()!==0) throw new RuntimeException('Uncommitted journal.');
                $row=DB::table('outgoing_transfer_attempts')->where('tx_hash',$expectedHash)->first();
                if (!$row||$row->status!=='processing'||!$row->active_sender) throw new RuntimeException('Missing claim.');
                if($this->uncertain) throw new RuntimeException('Simulated timeout.');
                return ['status'=>'submitted','hash'=>$expectedHash];
            }
        };
        $this->policy=new class extends ColdPaymentPolicy {
            public bool $reject=false;
            public function quote(array $intent): array {
                return ['amount_units'=>'1000000000000000000','asset_units'=>'5000000000000000000',
                    'native_units'=>'5000000000000000000','fee_units'=>'100'];
            }
            public function authorize(int $userId,string $fingerprint,string $units,string $balance,string $answer): void {
                if($this->reject) throw new RuntimeException('Authorization rejected.');
            }
        };
        $this->service=new ColdPaymentService($this->gateway,$this->policy);
    }
    protected function tearDown(): void {
        DB::purge('cold_payment_test');
        parent::tearDown();
    }
    private function prepare(): array {
        return $this->service->prepare(10,'session-A',1,'ETH',$this->recipient,'1','200');
    }
    public function test_committed_claim_and_no_replay(): void {
        $p=$this->prepare();
        $result=$this->service->submit(10,'session-A',$p['operation_id'],'fixture','');
        $this->assertSame('submitted',$result['status']);
        $this->assertSame(1,$this->gateway->calls);
        $this->assertNotNull(DB::table('cold_payment_tickets')->first()->consumed_at);
        $this->expectException(RuntimeException::class);
        $this->service->submit(10,'session-A',$p['operation_id'],'fixture','');
    }
    public function test_uncertain_broadcast_preserves_hash_and_sender_lock(): void {
        $this->gateway->uncertain=true;
        $p=$this->prepare();
        $result=$this->service->submit(10,'session-A',$p['operation_id'],'fixture','');
        $this->assertSame('unknown',$result['status']);
        $row=DB::table('outgoing_transfer_attempts')->first();
        $this->assertSame($result['hash'],$row->tx_hash);
        $this->assertNotNull($row->active_sender);
        $this->expectException(RuntimeException::class);
        $this->prepare();
    }
    public function test_wrong_session_rejected_before_broadcast(): void {
        $p=$this->prepare();
        try {$this->service->submit(10,'session-B',$p['operation_id'],'fixture','');$this->fail();}
        catch(RuntimeException) {$this->assertSame(0,$this->gateway->calls);}
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
    }
    public function test_authorization_failure_does_not_consume_ticket(): void {
        $p=$this->prepare();$this->policy->reject=true;
        try {$this->service->submit(10,'session-A',$p['operation_id'],'fixture','');$this->fail();}
        catch(RuntimeException) {$this->assertSame(0,$this->gateway->calls);}
        $this->assertNull(DB::table('cold_payment_tickets')->first()->consumed_at);
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
    }
    public function test_expired_ticket_rejected(): void {
        $p=$this->prepare();
        DB::table('cold_payment_tickets')->update(['expires_at'=>now()->subSecond()]);
        try {$this->service->submit(10,'session-A',$p['operation_id'],'fixture','');$this->fail();}
        catch(RuntimeException) {$this->assertSame(0,$this->gateway->calls);}
    }
    public function test_invalid_signature_has_no_journal_or_broadcast(): void {
        $p=$this->prepare();
        try {$this->service->submit(10,'session-A',$p['operation_id'],'invalid','');$this->fail();}
        catch(RuntimeException) {$this->assertSame(0,$this->gateway->calls);}
        $this->assertSame(0,DB::table('outgoing_transfer_attempts')->count());
        $this->assertNull(DB::table('cold_payment_tickets')->first()->consumed_at);
    }
    public function test_wrong_owner_or_hot_wallet_cannot_prepare(): void {
        try {$this->service->prepare(11,'session-A',1,'ETH',$this->recipient,'1','200');$this->fail();}
        catch(\Illuminate\Database\Eloquent\ModelNotFoundException) {}
        DB::table('wallets')->update(['storage_type'=>'hot']);
        try {$this->prepare();$this->fail();}
        catch(\Illuminate\Database\Eloquent\ModelNotFoundException) {}
        $this->assertSame(0,DB::table('cold_payment_tickets')->count());
    }
    public function test_broadcast_flag_blocks_submission(): void {
        $p=$this->prepare();config(['cold_payment.broadcast_enabled'=>false]);
        try {$this->service->submit(10,'session-A',$p['operation_id'],'fixture','');$this->fail();}
        catch(RuntimeException) {$this->assertSame(0,$this->gateway->calls);}
    }
}
