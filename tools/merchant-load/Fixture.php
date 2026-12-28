<?php
// CLI benchmark helper; no route, no production service changes.
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MerchantLoadFixture
{
    public static function schema(): void
    {
        foreach (['users', 'merchants'] as $name) {
            Schema::create($name, fn (Blueprint $t) => $t->id());
        }
        Schema::create('wallets', function (Blueprint $t) {
            $t->id(); $t->string('network'); $t->string('number');
        });
        Schema::create('merchant_wallets', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('merchant_id'); $t->string('network'); $t->string('number');
            $t->integer('status'); $t->string('merchant_transaction_id')->nullable(); $t->string('merchant_user_id')->nullable();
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
        ] as $migration) (require database_path('migrations/'.$migration))->up();

        foreach (range(1,10) as $merchant) DB::table('merchants')->insert(['id'=>$merchant]);
        DB::table('currencies')->insert([
            ['id'=>1,'name'=>'USDT (erc20)','network'=>'ethereum'],
            ['id'=>2,'name'=>'USDT (trc20)','network'=>'tron'],
        ]);
        foreach (['ethereum','tron'] as $network)
            DB::table('crypto_scan_boundaries')->insert(['network'=>$network,'first_credit_block'=>100]);
    }
    /** Test-only deterministic address bytes, no key generation or wallet API. */
    public static function fixtureAddress(string $network,int $id): string
    {
        $hex=substr(hash('sha256','load-fixture-address-'.$id),0,40);
        if ($network==='ethereum') return '0x'.$hex;
        $body=hex2bin('41'.$hex);
        $bytes=$body.substr(hash('sha256',hash('sha256',$body,true),true),0,4);
        $digits=[0];
        foreach (str_split($bytes) as $byte) {
            $carry=ord($byte);
            foreach ($digits as &$digit) {
                $carry+=$digit*256;
                $digit=$carry%58;
                $carry=intdiv($carry,58);
            }
            unset($digit);
            while ($carry>0) {$digits[]=$carry%58;$carry=intdiv($carry,58);}
        }
        $alphabet='123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        return implode('',array_map(fn($d)=>$alphabet[$d],array_reverse($digits)));
    }

    public static function order(int $id,string $network): void
    {
        $merchant=($id-1)%10+1;
        $address=self::fixtureAddress($network,$id);
        check($address===\App\Services\Operations\RecipientAddress::canonical($network,$address),'Invalid synthetic address');
        $external='load-order-'.$id;
        DB::table('merchant_wallets')->insert([
            'id'=>$id,'merchant_id'=>$merchant,'network'=>$network,'number'=>$address,
            'status'=>1,'merchant_transaction_id'=>$external,'merchant_user_id'=>(string)$id,
        ]);
        DB::table('merchant_transactions')->insert([
            'id'=>$id,'merchant_id'=>$merchant,'type_transactions'=>1,'status'=>1,'network'=>$network,
            'wallet_to'=>$address,'merchant_system_transaction_id'=>$external,'merchant_system_user_id'=>(string)$id,
            'sum'=>'100','currency_id'=>$network==='ethereum'?1:2,'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('merchant_deposit_requests')->insert([
            'merchant_id'=>$merchant,'merchant_transaction_id'=>$id,'request_key'=>hash('sha256',$external),
            'request_hash'=>hash('sha256','request-'.$external),'created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    public static function receipt(int $event,int $order,string $network,string $units,string $state='verified'): void
    {
        DB::table('incoming_transfer_events')->insert([
            'id'=>$event,'network'=>$network,'recipient'=>self::fixtureAddress($network,$order),
            'sender'=>self::fixtureAddress($network,999999),
            'tx_hash'=>hash('sha256','load-tx-'.$event),'event_key'=>'log:0','block_hash'=>str_repeat('c',64),
            'block_number'=>101,'asset'=>'USDT','token_address'=>$network==='ethereum'?'0x'.str_repeat('3',40):self::fixtureAddress('tron',999998),
            'amount_units'=>$units,'decimals'=>6,'payload_hash'=>hash('sha256','load-payload-'.$event),
            'status'=>$state,'created_at'=>now(),'updated_at'=>now(),
        ]);
    }

}
