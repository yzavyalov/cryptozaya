<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('merchant_funding_policies', function (Blueprint $t) {
            $t->id();
            $t->foreignId('merchant_id')->constrained('merchants')->restrictOnDelete();
            $t->string('network',16);
            $t->string('asset',16);
            $t->foreignId('main_wallet_id')->constrained('merchant_wallets')->restrictOnDelete();
            $t->foreignId('payout_wallet_id')->constrained('merchant_wallets')->restrictOnDelete();
            $t->string('main_address',100);
            $t->string('payout_address',100);
            $t->boolean('automatic')->default(false);
            $t->string('minimum_units',78);
            $t->string('target_units',78);
            $t->unsignedBigInteger('revision')->default(1);
            $t->timestamp('next_check_at')->nullable();
            $t->timestamps();
            $t->unique(['merchant_id','network','asset'],'merchant_funding_policy_identity');
            $t->index(['automatic','next_check_at']);
        });
        Schema::create('merchant_funding_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('merchant_id')->constrained('merchants')->restrictOnDelete();
            $t->foreignId('main_wallet_id')->constrained('merchant_wallets')->restrictOnDelete();
            $t->foreignId('payout_wallet_id')->constrained('merchant_wallets')->restrictOnDelete();
            $t->unsignedBigInteger('active_wallet_id')->nullable()->unique();
            $t->string('network',16);
            $t->string('asset',16);
            $t->string('main_address',100);
            $t->string('payout_address',100);
            $t->string('kind',16);
            $t->char('request_key',64)->nullable();
            $t->foreignId('policy_id')->nullable()->constrained('merchant_funding_policies')->restrictOnDelete();
            $t->unsignedBigInteger('policy_revision')->nullable();
            $t->string('amount_units',78)->nullable();
            $t->string('state',20);
            $t->unsignedBigInteger('finalized_block')->nullable();
            $t->timestamps();
            $t->unique(['merchant_id','request_key']);
            $t->index(['network','state','created_at'],'merchant_funding_request_discovery');
            $t->index(['payout_wallet_id','asset','state'],'merchant_funding_request_payout');
        });
        Schema::create('merchant_funding_transfers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreign('id')->references('id')->on('outgoing_transfer_attempts')->restrictOnDelete();
            $t->uuid('funding_request_id')->unique();
            $t->foreign('funding_request_id')->references('id')->on('merchant_funding_requests')->restrictOnDelete();
            $t->string('amount_units',78);
            $t->string('max_fee_units',78);
            $t->longText('signed_payload')->nullable();
            $t->timestamp('signed_at')->nullable();
            $t->timestamp('broadcast_claimed_at')->nullable();
            $t->timestamp('finalized_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Funding audit records must be preserved.');
    }
};
