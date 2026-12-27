<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('merchant_sweep_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('merchant_id')->constrained('merchants')->restrictOnDelete();
            $table->foreignId('merchant_transaction_id')->constrained('merchant_transactions')->restrictOnDelete();
            $table->foreignId('source_wallet_id')->constrained('merchant_wallets')->restrictOnDelete();
            $table->foreignId('main_wallet_id')->constrained('merchant_wallets')->restrictOnDelete();
            // The future executor may release this only after a proven terminal disposition.
            $table->unsignedBigInteger('active_wallet_id')->nullable()->unique('msb_active_wallet_unique');
            $table->string('network', 16);
            $table->string('asset', 8);
            $table->unsignedTinyInteger('decimals');
            $table->string('source_address', 42);
            $table->string('main_address', 42);
            $table->string('principal_units', 78);
            $table->unsignedInteger('receipt_count');
            $table->string('state', 24)->default('planned');
            $table->string('source_asset_units', 78)->nullable();
            $table->string('source_native_units', 78)->nullable();
            $table->string('sweep_fee_units', 78)->nullable();
            $table->string('funding_units', 78)->nullable();
            $table->string('main_native_units', 78)->nullable();
            $table->string('funding_fee_units', 78)->nullable();
            $table->timestamp('quoted_at')->nullable();
            $table->timestamp('quote_expires_at')->nullable();
            $table->string('last_result', 40)->nullable();
            $table->timestamps();
            $table->index(['network', 'state', 'id'], 'msb_network_state_idx');
            $table->index(['merchant_id', 'state'], 'msb_merchant_state_idx');
        });
        Schema::create('merchant_sweep_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incoming_transfer_credit_id')->unique('msr_credit_unique')
                ->constrained('incoming_transfer_credits')->restrictOnDelete();
            $table->uuid('sweep_batch_id');
            $table->foreign('sweep_batch_id')->references('id')->on('merchant_sweep_batches')->restrictOnDelete();
            $table->string('amount_units', 78);
            $table->timestamps();
            $table->index('sweep_batch_id', 'msr_batch_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Sweep reservations and receipt attribution must be preserved.');
    }
};
