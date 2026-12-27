<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('incoming_transfer_credits', function (Blueprint $table) {
            // Keep a supporting index for the foreign key before removing uniqueness.
            $table->index('merchant_transaction_id', 'itc_merchant_transaction_idx');
        });
        Schema::table('incoming_transfer_credits', function (Blueprint $table) {
            $table->dropUnique('incoming_transfer_credits_merchant_transaction_id_unique');
        });
        Schema::table('merchant_transactions', function (Blueprint $table) {
            $table->index(['merchant_id', 'type_transactions', 'network', 'merchant_system_transaction_id'], 'mt_deposit_order_lookup_idx');
        });
        Schema::table('merchant_deposit_requests', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable();
        });
        Schema::table('merchant_callback_outbox', function (Blueprint $table) {
            $table->unsignedBigInteger('receipt_sequence')->default(0);
            $table->unique(['merchant_transaction_id', 'event', 'receipt_sequence'], 'mco_receipt_event_unique');
        });
        Schema::table('merchant_callback_outbox', function (Blueprint $table) {
            $table->dropUnique('merchant_callback_outbox_merchant_transaction_id_event_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Multiple receipts and callback history must be preserved.');
    }
};
