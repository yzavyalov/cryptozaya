<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('merchant_integration_settings', function (Blueprint $table) {
            $table->foreignId('merchant_id')->primary()->constrained('merchants')->restrictOnDelete();
            $table->text('encrypted_token')->nullable();
            $table->timestamp('token_issued_at')->nullable();
            $table->uuid('token_revision')->nullable();
            $table->string('integration_mode', 16)->default('h2h');
            $table->json('payment_wallets')->nullable();
            $table->string('requested_callback_url', 512)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve merchant credentials and integration configuration.');
    }
};
