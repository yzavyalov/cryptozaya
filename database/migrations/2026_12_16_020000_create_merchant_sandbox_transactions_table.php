<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('merchant_sandbox_transactions',function(Blueprint $t){
            $t->uuid('id')->primary();
            $t->foreignId('merchant_id')->constrained('merchants')->restrictOnDelete();
            $t->string('request_key',64);
            $t->string('request_hash',64);
            $t->string('transaction_id',128);
            $t->string('user_id',18);
            $t->string('type',8);
            $t->string('network',16);
            $t->string('currency',20);
            $t->decimal('amount',16,8);
            $t->string('address',42)->nullable();
            $t->string('status',16)->default('created');
            $t->timestamps();
            $t->unique(['merchant_id','request_key']);
        });
    }
    public function down(): void { Schema::dropIfExists('merchant_sandbox_transactions'); }
};
