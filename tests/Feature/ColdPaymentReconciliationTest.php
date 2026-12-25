<?php
namespace Tests\Feature;

use App\Services\Ethereum\EthereumService;
use App\Services\Operations\OutgoingReconciliationService;
use App\Services\Security\InternalHmac;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema,Http};
use Tests\TestCase;

class ColdPaymentReconciliationTest extends TestCase
{
    private string $id='84c3c4d8-6ab5-4dbf-9f4f-021b820702ba';
    private string $sender='0x1111111111111111111111111111111111111111';
    private string $recipient='0x2222222222222222222222222222222222222222';
    private OutgoingReconciliationService $service;

    protected function setUp(): void {
        parent::setUp();
        config(['database.default'=>'cold_reconcile_test','database.connections.cold_reconcile_test'=>[
            'driver'=>'sqlite','database'=>':memory:','prefix'=>'','foreign_key_constraints'=>true
        ]]);
        DB::purge('cold_reconcile_test');
        (require database_path('migrations/2026_12_15_200000_create_outgoing_transfer_attempts_table.php'))->up();
        Schema::table('outgoing_transfer_attempts',fn(Blueprint $t)=>$t->string('source',20)->default('manual'));
        (require database_path('migrations/2026_12_25_150000_create_cold_payment_tickets_table.php'))->up();
        Http::preventStrayRequests();
        $this->service=app(OutgoingReconciliationService::class);
    }
    protected function tearDown(): void {
        DB::purge('cold_reconcile_test');
        parent::tearDown();
    }
    private function createTestTransfer(string $status='unknown',bool $cold=true,bool $old=true,bool $tron=false): object {
        $network=$tron?'tron':'ethereum';
        $sender=$tron?'TBXSw8fM4jpQkGc6zZjsVABFpVN7UvXPdV':$this->sender;
        $recipient=$tron?'TD5gsCwxykWsLN9aPrq2TAfNjByuZKYp4E':$this->recipient;
        DB::table('outgoing_transfer_attempts')->insert([
            'id'=>$this->id,'user_id'=>10,'wallet_id'=>1,'wallet_type'=>'wallet','source'=>'manual',
            'network'=>$network,'sender'=>$sender,'recipient'=>$recipient,'asset'=>$tron?'TRX':'ETH','amount'=>'1',
            'request_hash'=>str_repeat('b',64),'status'=>$status,'tx_hash'=>($tron?'':'0x').str_repeat('a',64),
            'active_sender'=>hash('sha256',$network.':'.$sender),'created_at'=>now()->subMinutes(10),
            'updated_at'=>$old?now()->subMinutes(6):now(),
        ]);
        if($cold) DB::table('cold_payment_tickets')->insert([
            'id'=>$this->id,'user_id'=>10,'wallet_id'=>1,'session_hash'=>str_repeat('c',64),
            'intent'=>'{}','unsigned_payload'=>'fixture','fee_units'=>'100',
            'expires_at'=>now()->subMinutes(9),'consumed_at'=>now()->subMinutes(10),
            'created_at'=>now()->subMinutes(10),'updated_at'=>now()->subMinutes(10),
        ]);
        return $this->row();
    }
    private function row(): object {
        return DB::table('outgoing_transfer_attempts')->where('id',$this->id)->first();
    }
    private function evidence(object $row,array $changes=[]): array {
        return array_replace([
            'found'=>true,'hash'=>$row->tx_hash,'chain_id'=>'1','from'=>$row->sender,
            'to'=>$row->recipient,'value_wei'=>'1000000000000000000','input'=>'0x',
            'block_number'=>100,'confirmations'=>80,'finalized'=>true,'status'=>'confirmed',
        ],$changes);
    }
    private function mockEth(object $row,array $changes=[]): void {
        $this->mock(EthereumService::class,function($m)use($row,$changes){
            $m->shouldReceive('getTransactionInfo')->once()->with($row->tx_hash)->andReturn($this->evidence($row,$changes));
        });
    }
    public function test_unknown_cold_payment_confirmed_by_finalized_evidence(): void {
        $row=$this->createTestTransfer();
        $this->mockEth($row);
        $this->assertSame(1,$this->service->candidates()->count());
        $this->assertTrue($this->service->reconcile($row));
        $this->assertSame('confirmed',$this->row()->status);
        $this->assertNull($this->row()->active_sender);
        $this->assertFalse($this->service->reconcile($this->row()));
    }
    public function test_unknown_without_evidence_keeps_lock(): void {
        $row=$this->createTestTransfer();
        $this->mockEth($row,['found'=>false]);
        $this->assertFalse($this->service->reconcile($row));
        $this->assertSame('unknown',$this->row()->status);
        $this->assertSame($row->active_sender,$this->row()->active_sender);
    }
    public function test_cold_not_finalized_keeps_lock(): void {
        $row=$this->createTestTransfer();
        $this->mockEth($row,['finalized'=>false]);
        $this->assertFalse($this->service->reconcile($row));
        $this->assertSame($row->active_sender,$this->row()->active_sender);
    }
    public function test_mismatched_amount_keeps_lock(): void {
        $row=$this->createTestTransfer();
        $this->mockEth($row,['value_wei'=>'2']);
        $this->assertFalse($this->service->reconcile($row));
        $this->assertSame($row->active_sender,$this->row()->active_sender);
    }
    public function test_old_processing_claim_reconciled(): void {
        $row=$this->createTestTransfer('processing');
        $this->mockEth($row,['status'=>'failed']);
        $this->assertSame(1,$this->service->candidates()->count());
        $this->assertTrue($this->service->reconcile($row));
        $this->assertSame('failed',$this->row()->status);
        $this->assertNull($this->row()->active_sender);
    }
    public function test_recent_processing_not_reconciled(): void {
        $row=$this->createTestTransfer('processing',true,false);
        $this->assertSame(0,$this->service->candidates()->count());
        $this->assertFalse($this->service->reconcile($row));
    }
    public function test_unknown_hot_not_reconciled(): void {
        $row=$this->createTestTransfer('unknown',false);
        $this->assertSame(0,$this->service->candidates()->count());
        $this->assertFalse($this->service->reconcile($row));
    }
    public function test_submitted_hot_legacy_behavior_preserved(): void {
        $row=$this->createTestTransfer('submitted',false);
        $this->mockEth($row,['finalized'=>false]);
        $this->assertSame(1,$this->service->candidates()->count());
        $this->assertTrue($this->service->reconcile($row));
        $this->assertSame('confirmed',$this->row()->status);
    }
    public function test_unknown_tron_confirmed_with_matching_solid_evidence(): void {
        $row=$this->createTestTransfer('unknown',true,true,true);
        Http::fake([
            'https://api.trongrid.io/walletsolidity/gettransactioninfobyid'=>Http::response(['id'=>$row->tx_hash,'blockNumber'=>123]),
            'https://api.trongrid.io/walletsolidity/gettransactionbyid'=>Http::response([
                'txID'=>$row->tx_hash,'ret'=>[['contractRet'=>'SUCCESS']],
                'raw_data'=>['contract'=>[['type'=>'TransferContract','parameter'=>['value'=>[
                    'owner_address'=>'41'.str_repeat('11',20),'to_address'=>'41'.str_repeat('22',20),'amount'=>1000000
                ]]]]]
            ]),
        ]);
        $this->assertTrue($this->service->reconcile($row));
        $this->assertSame('confirmed',$this->row()->status);
        $this->assertNull($this->row()->active_sender);
        Http::assertSentCount(2);
    }
    public function test_hmac_php_fixed_vector(): void {
        $this->assertSame('25e6ef26e5f1c2dde8141cac2d96ed8fb277648f9325bfe8dfb86c9b2a94d65e',InternalHmac::signature(str_repeat('x',64),'POST','/cold-wallet/prepare',
            '1798200000',str_repeat('ab',16),'{"network":"tron","amount":"1"}'));
    }
}
