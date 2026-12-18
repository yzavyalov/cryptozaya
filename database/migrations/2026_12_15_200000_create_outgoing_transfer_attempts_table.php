<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('outgoing_transfer_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('wallet_type', 32);
            $table->unsignedBigInteger('wallet_id');
            $table->string('network', 16);
            $table->string('sender', 100);
            $table->string('recipient', 100);
            $table->string('asset', 16);
            $table->decimal('amount', 36, 18);
            $table->char('request_hash', 64);
            $table->string('status', 20);
            $table->char('active_sender', 64)->nullable()->unique();
            $table->string('tx_hash', 66)->nullable();
            $table->unique(['network', 'tx_hash']);
            $table->timestamps();
        });
    }
    public function down(): void
    {
        throw new RuntimeException('Financial audit records must not be dropped by rollback.');
    }
};
