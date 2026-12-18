<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('incoming_transfer_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incoming_transfer_event_id')->unique()->constrained('incoming_transfer_events')->restrictOnDelete();
            $table->string('wallet_type',16);
            $table->unsignedBigInteger('wallet_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('merchant_id')->nullable()->constrained('merchants')->restrictOnDelete();
            $table->foreignId('merchant_transaction_id')->nullable()->unique()->constrained('merchant_transactions')->restrictOnDelete();
            $table->string('network',16);
            $table->string('asset',8);
            $table->string('amount_units',78);
            $table->unsignedTinyInteger('decimals');
            $table->timestamps();
        });
    }
    public function down(): void { throw new RuntimeException('Financial ledger rollback requires manual review'); }
};
