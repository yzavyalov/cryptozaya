<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
 public function up(): void {
  if (DB::table('merchant_wallets')->whereIn('status',[2,3])->groupBy('merchant_id','network','status')->havingRaw('COUNT(*) > 1')->exists()) throw new RuntimeException('Duplicate main or withdrawal wallets; resolve manually.');
  Schema::table('merchant_transactions',function(Blueprint $t){$t->decimal('sum',26,18)->change();});
  Schema::table('merchant_wallets',function(Blueprint $t){$t->unsignedTinyInteger('exclusive_status')->nullable()->storedAs('CASE WHEN status IN (2,3) THEN status ELSE NULL END'); $t->unique(['merchant_id','network','exclusive_status'],'mw_exclusive_role_unique');});
  Schema::create('merchant_deposit_requests',function(Blueprint $t){$t->id();$t->foreignId('merchant_id')->constrained();$t->string('request_key',64);$t->string('request_hash',64);$t->foreignId('merchant_transaction_id')->constrained('merchant_transactions');$t->unique(['merchant_id','request_key'],'mdr_request_unique');$t->unique('merchant_transaction_id');$t->timestamps();});
 }
 public function down(): void {throw new RuntimeException('Financial migration cannot be automatically reversed.');}
};
