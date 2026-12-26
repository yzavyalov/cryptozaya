<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('merchant_processing_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 24);
            $table->string('subject_id', 36);
            $table->string('queue', 40);
            $table->string('state', 16)->default('ready');
            $table->unsignedBigInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->string('last_result', 32)->nullable();
            $table->timestamps();

            $table->unique(['kind', 'subject_id'], 'mpt_subject_unique');
            $table->index(['state', 'next_attempt_at', 'id'], 'mpt_due_idx');
            $table->index(['state', 'lease_until', 'id'], 'mpt_lease_idx');
            $table->index(['queue', 'state'], 'mpt_queue_state_idx');
        });

        Schema::table('merchant_wallets', function (Blueprint $table) {
            $table->index(['network', 'number'], 'mp_wallet_lookup_idx');
        });
        Schema::table('outgoing_transfer_attempts', function (Blueprint $table) {
            $table->index(['source', 'status', 'network', 'id'], 'mp_outgoing_lookup_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve merchant processing history. Use an audited forward migration.');
    }
};
