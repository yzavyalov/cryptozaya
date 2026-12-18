<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('merchant_callback_outbox', function(Blueprint $t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('merchant_id');
            $t->unsignedBigInteger('merchant_transaction_id');
            $t->string('event',40);
            $t->text('payload');
            $t->string('status',20)->default('pending');
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->timestamp('lease_until')->nullable();
            $t->uuid('lease_token')->nullable();
            $t->unsignedSmallInteger('http_status')->nullable();
            $t->timestamps();
            $t->unique(['merchant_transaction_id','event']);
            $t->index(['status','next_attempt_at']);
        });
    }
    public function down(): void { throw new RuntimeException('Preserve callback history'); }
};
