<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merchant_sandbox_callback_outbox', function (Blueprint $t) {
            $t->uuid('id')->primary();

            $t->unsignedBigInteger('merchant_id');

            $t->uuid('sandbox_transaction_id');

            $t->foreign(
                'sandbox_transaction_id',
                'msco_transaction_fk'
            )
                ->references('id')
                ->on('merchant_sandbox_transactions')
                ->restrictOnDelete();

            $t->string('event', 40);
            $t->text('payload');

            $t->string('status', 20)->default('pending');
            $t->unsignedInteger('attempts')->default(0);

            $t->timestamp('next_attempt_at')->nullable();
            $t->timestamp('lease_until')->nullable();
            $t->uuid('lease_token')->nullable();

            $t->unsignedSmallInteger('http_status')->nullable();

            $t->timestamps();

            $t->unique(
                ['sandbox_transaction_id', 'event'],
                'msco_transaction_event_unique'
            );

            $t->index(
                ['status', 'next_attempt_at'],
                'msco_status_next_attempt_idx'
            );
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve callback history');
    }
};
