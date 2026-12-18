<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('outgoing_transfer_attempts', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->string('source', 20)->default('manual');
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('merchant_transaction_id')->nullable()->unique();
            $table->char('merchant_request_key', 64)->nullable()->unique();
        });
    }
    public function down(): void { throw new RuntimeException('Financial audit records must be preserved.'); }
};
