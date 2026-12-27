<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('merchant_balance_refreshes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('merchant_id')->constrained('merchants')->restrictOnDelete();
            $t->foreignId('wallet_id')->constrained('merchant_wallets')->restrictOnDelete();
            $t->string('network',16);
            $t->string('address',42);
            $t->unsignedTinyInteger('wallet_role');
            $t->string('asset',8);
            $t->string('state',16)->default('pending');
            $t->char('active_key',64)->nullable()->unique();
            $t->timestamps();
            $t->index(['network','state','id'],'mbr_state_idx');
        });
        Schema::create('merchant_wallet_balance_snapshots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('merchant_id')->constrained('merchants')->restrictOnDelete();
            $t->foreignId('wallet_id')->constrained('merchant_wallets')->restrictOnDelete();
            $t->uuid('refresh_id');
            $t->foreign('refresh_id')->references('id')->on('merchant_balance_refreshes')->restrictOnDelete();
            $t->string('network',16);
            $t->string('address',42);
            $t->unsignedTinyInteger('wallet_role');
            $t->string('asset',8);
            $t->string('balance_units',78);
            $t->timestamp('observed_at');
            $t->timestamps();
            $t->unique(['wallet_id','asset'],'mwbs_wallet_asset_unique');
            $t->index(['merchant_id','network','asset'],'mwbs_merchant_idx');
        });
        Schema::create('merchant_payout_reservations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('merchant_id')->constrained('merchants')->restrictOnDelete();
            $t->foreignId('wallet_id')->constrained('merchant_wallets')->restrictOnDelete();
            $t->string('network',16);
            $t->string('sender',42);
            $t->string('recipient',42);
            $t->string('asset',8);
            $t->string('amount_units',78);
            $t->string('native_asset',8);
            $t->string('network_fee_units',78);
            $t->char('request_key',64);
            $t->char('request_hash',64);
            $t->string('state',16)->default('held');
            $t->timestamp('quote_started_at');
            $t->timestamp('cancelled_at')->nullable();
            $t->timestamps();
            $t->unique(['merchant_id','request_key'],'mpr_request_unique');
            $t->index(['wallet_id','state'],'mpr_wallet_state_idx');
            $t->index(['merchant_id','state'],'mpr_merchant_state_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Merchant balance observations and financial reservations must be preserved.');
    }
};
