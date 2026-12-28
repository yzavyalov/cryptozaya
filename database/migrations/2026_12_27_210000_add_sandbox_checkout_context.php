<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('merchant_sandbox_transactions', function (Blueprint $t) {
            $t->string('integration_mode', 8)->nullable();
            $t->string('requested_units', 32)->nullable();
            $t->string('received_units', 32)->nullable();
        });
    }
    public function down(): void {
        throw new RuntimeException('Preserve sandbox checkout history');
    }
};
