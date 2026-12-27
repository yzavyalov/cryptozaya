<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('merchant_payout_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('merchant_id')->constrained('merchants')->restrictOnDelete();
            $t->foreignId('wallet_id')->constrained('merchant_wallets')->restrictOnDelete();
            $t->foreignId('merchant_transaction_id')->unique()->constrained('merchant_transactions')->restrictOnDelete();
            $t->uuid('reservation_id')->nullable()->unique();
            $t->foreign('reservation_id')->references('id')->on('merchant_payout_reservations')->restrictOnDelete();
            $t->string('network',16);
            $t->string('asset',8);
            $t->string('sender',42);
            $t->string('recipient',42);
            $t->string('amount_units',78);
            $t->string('max_fee_units',78)->nullable();
            $t->foreignId('currency_id')->constrained('currencies')->restrictOnDelete();
            $t->string('external_transaction_id',128);
            $t->string('external_user_id',128);
            $t->char('request_key',64)->unique();
            $t->char('request_hash',64);
            $t->string('state',20)->default('queued');
            $t->string('failure_code',40)->nullable();
            $t->longText('signed_payload')->nullable();
            $t->timestamp('signed_at')->nullable();
            $t->timestamp('broadcast_claimed_at')->nullable();
            $t->timestamp('finalized_at')->nullable();
            $t->timestamps();
            $t->index(['network','state','created_at'],'mprq_queue_idx');
            $t->index(['merchant_id','state'],'mprq_merchant_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Payout request and broadcast audit records must be preserved.');
    }
};
