<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('merchant_fee_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->restrictOnDelete();
            $table->foreignId('main_wallet_id')->constrained('merchant_wallets')->restrictOnDelete();
            $table->string('network',16);
            $table->string('asset',8);
            $table->unsignedTinyInteger('decimals');
            $table->string('main_address',42);
            // Remainder of the exact 1/200 fee, in 1/200 minimal-unit fractions.
            $table->unsignedSmallInteger('sweep_remainder')->default(0);
            $table->timestamps();
            $table->unique(['main_wallet_id','asset'],'mfa_wallet_asset_unique');
        });
        Schema::create('merchant_fee_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('fee_account_id')->constrained('merchant_fee_accounts')->restrictOnDelete();
            $table->foreignId('merchant_id')->constrained('merchants')->restrictOnDelete();
            $table->foreignId('main_wallet_id')->constrained('merchant_wallets')->restrictOnDelete();
            $table->string('network',16);
            $table->string('asset',8);
            $table->unsignedTinyInteger('decimals');
            $table->string('main_address',42);
            $table->string('service_address',42);
            $table->string('kind',16);
            $table->string('fee_units',78);
            $table->unsignedInteger('entry_count');
            $table->string('state',24)->default('planned');
            $table->timestamps();
            $table->index(['network','state','id'],'mfb_network_state_idx');
            $table->index(['fee_account_id','state'],'mfb_account_state_idx');
        });
        Schema::create('merchant_fee_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fee_account_id')->constrained('merchant_fee_accounts')->restrictOnDelete();
            $table->string('source_type',16);
            $table->string('source_id',64);
            $table->string('evidence_hash',64);
            $table->string('classification',24);
            $table->unsignedSmallInteger('rate_bps');
            $table->string('base_units',78);
            $table->string('fee_units',78);
            $table->unsignedSmallInteger('carry_before')->default(0);
            $table->unsignedSmallInteger('carry_after')->default(0);
            $table->string('state',24);
            $table->string('reason',64)->nullable();
            $table->uuid('fee_batch_id')->nullable();
            $table->foreign('fee_batch_id')->references('id')->on('merchant_fee_batches')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['source_type','source_id'],'mfe_source_unique');
            $table->index(['fee_account_id','state','classification','id'],'mfe_pending_idx');
            $table->index('fee_batch_id','mfe_batch_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Fee accounting records and reservations must be preserved.');
    }
};
