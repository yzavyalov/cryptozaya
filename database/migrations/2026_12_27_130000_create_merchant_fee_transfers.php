<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('merchant_fee_transfers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreign('id')->references('id')->on('outgoing_transfer_attempts')->restrictOnDelete();
            $table->uuid('fee_batch_id')->unique();
            $table->foreign('fee_batch_id')->references('id')->on('merchant_fee_batches')->restrictOnDelete();
            $table->string('amount_units',78);
            $table->string('max_fee_units',78);
            $table->longText('signed_payload')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('broadcast_claimed_at')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Fee transfer audit records must be preserved.');
    }
};
