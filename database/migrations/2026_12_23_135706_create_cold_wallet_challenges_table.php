<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'cold_wallet_challenges',
            function (Blueprint $table) {
                $table->uuid('id')->primary();

                $table->foreignId('user_id')
                    ->constrained('users')
                    ->cascadeOnDelete();

                $table->string('session_hash', 64);

                $table->string('network', 16);

                $table->string('address', 128);

                $table->text('message');

                $table->timestamp('expires_at');

                $table->timestamp('consumed_at')
                    ->nullable();

                $table->timestamps();

                $table->index([
                    'user_id',
                    'expires_at',
                ]);

                $table->index('expires_at');
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'cold_wallet_challenges'
        );
    }
};
