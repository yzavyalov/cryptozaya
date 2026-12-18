<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('incoming_transfer_events', function (Blueprint $table) {
            $table->id();
            $table->string('network', 16);
            $table->string('tx_hash', 64);
            $table->string('event_key', 32);
            $table->string('block_hash', 64);
            $table->unsignedBigInteger('block_number');
            $table->string('asset', 8);
            $table->string('token_address', 42)->nullable();
            $table->string('sender', 42);
            $table->string('recipient', 42);
            $table->string('amount_units', 78);
            $table->unsignedTinyInteger('decimals');
            $table->string('payload_hash', 64);
            $table->string('status', 24)->default('observed');
            $table->timestamps();
            $table->unique(['network','tx_hash','event_key'], 'incoming_event_identity');
            $table->index(['status','id']);
        });
    }
    public function down(): void { Schema::dropIfExists('incoming_transfer_events'); }
};
