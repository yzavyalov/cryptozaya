<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('merchant_deposit_requests', function (Blueprint $table) {
            // Immutable public presentation preferences, never credentials.
            $table->json('payment_context')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve deposit payment configurations.');
    }
};
