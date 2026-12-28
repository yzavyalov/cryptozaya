<?php
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Services\Operations\Ledger\MerchantLedgerCheckpoints;

function initialize(string $run): void {
    check((int)DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema=DATABASE()')->n===0,'10C database must be empty');
    MerchantLoadFixture::schema();
    Schema::table('merchants',function($t){$t->integer('status')->default(2);$t->string('token')->nullable();});
    Schema::table('merchant_wallets',fn($t)=>$t->text('private_key')->nullable());
    foreach ([
        "2026_12_27_100000_create_merchant_sweep_plans.php",
        "2026_12_27_110000_create_merchant_sweep_transfers.php",
        "2026_12_27_120000_create_merchant_fee_ledger.php",
        "2026_12_27_130000_create_merchant_fee_transfers.php",
        "2026_12_27_140000_create_merchant_balance_accounting.php",
        "2026_12_27_150000_create_merchant_financial_ledger.php",
        "2026_12_27_160000_create_merchant_payout_funding.php",
        "2026_12_27_170000_create_merchant_payout_requests.php",
    ] as $migration) (require database_path("migrations/".$migration))->up();
    Schema::create('cz_load_control',function($t){
        $t->id();$t->string('run',64);$t->boolean('stop')->default(false);$t->boolean('crash_ready')->default(false);
        $t->uuid('crash_id')->nullable();$t->boolean('intake_go')->default(false);
    });
    Schema::create('cz_load_workers',function($t){
        $t->string('slot',32)->primary();$t->unsignedInteger('pid');$t->unsignedInteger('processed')->default(0);
        $t->unsignedInteger('lock_retries')->default(0);$t->boolean('finished')->default(false);
        $t->unsignedInteger('pop_transport_retries')->default(0);$t->unsignedInteger('ack_transport_retries')->default(0);
    });
    Schema::create('cz10c_chain_wallets',function($t){
        $t->string('address',42)->primary();$t->string('network',16);$t->string('token_units',78);$t->string('native_units',78);$t->unsignedBigInteger('block_number');
    });
    Schema::create('cz10c_chain_transfers',function($t){
        $t->string('hash',66)->primary();$t->uuid('operation_id')->unique();$t->string('network',16);
        $t->string('sender',42);$t->string('recipient',42);$t->string('units',78);$t->unsignedBigInteger('block_number');$t->unsignedInteger('calls');
    });
    Schema::create('cz10c_callback_attempts',function($t){
        $t->uuid('event_id');$t->unsignedInteger('attempt');$t->char('body_hash',64);$t->unsignedInteger('http_status');$t->primary(['event_id','attempt']);
    });
    Schema::create('cz10c_intakes',function($t){$t->string('slot',32)->primary();$t->uuid('operation_id');});
    DB::table('cz_load_control')->insert(['id'=>1,'run'=>$run]);
    foreach([11,12] as $m) DB::table('merchants')->insert(['id'=>$m,'status'=>2]);
    foreach(range(1,12) as $m) {
        DB::table('merchants')->where('id',$m)->update(['token'=>hash('sha256','10c-only-'.$m)]);
        foreach(['ethereum','tron'] as $i=>$network) {
            $id=10000+2*$m+$i;
            $addr=MerchantLoadFixture::fixtureAddress($network,$id);
            DB::table('merchant_wallets')->insert(['id'=>$id,'merchant_id'=>$m,'network'=>$network,'number'=>$addr,'status'=>2,'private_key'=>'10c-not-a-private-key']);
            DB::table('cz10c_chain_wallets')->insert(['address'=>$addr,'network'=>$network,'token_units'=>$m===11?'100000000':'10000000000',
                'native_units'=>'1000000000','block_number'=>100]);
            $s=app(MerchantLedgerCheckpoints::class);$checkpoint=$s->request($m,$id,'opening');
            check($s->process($checkpoint)==='done' && $s->approve($m,$checkpoint)==='done','Opening failed');
        }
    }
    foreach(range(1,175) as $i) MerchantLoadFixture::order($i,$i%2?'ethereum':'tron');
    check((int)DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' AND engine<>'InnoDB'")->n===0,'Non-InnoDB table');
}
