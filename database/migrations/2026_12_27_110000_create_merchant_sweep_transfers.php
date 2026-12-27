<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('merchant_sweep_transfers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreign('id')->references('id')->on('outgoing_transfer_attempts')->restrictOnDelete();
            $table->uuid('sweep_batch_id');
            $table->foreign('sweep_batch_id')->references('id')->on('merchant_sweep_batches')->restrictOnDelete();
            $table->string('purpose', 12);
            $table->string('amount_units', 78);
            $table->string('max_fee_units', 78);
            $table->longText('signed_payload')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('broadcast_claimed_at')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();
            // At most one automatic funding and one collection per reservation.
            $table->unique(['sweep_batch_id','purpose'], 'mst_batch_purpose_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Sweep transfer audit records must be preserved.');
    }
};
