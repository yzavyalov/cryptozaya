<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('cold_payment_tickets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('wallet_id');
            $table->char('session_hash',64);
            $table->text('intent');
            $table->text('unsigned_payload');
            $table->string('fee_units',78);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id','expires_at']);
        });
    }
    public function down(): void {
        throw new RuntimeException('Cold payment ticket history must be preserved.');
    }
};
