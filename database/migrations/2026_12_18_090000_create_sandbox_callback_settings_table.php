<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sandbox_callback_settings',function(Blueprint $t) {
            $t->unsignedBigInteger('merchant_id')->primary();
            $t->foreign('merchant_id','scs_merchant_fk')->references('id')->on('merchants')->restrictOnDelete();
            $t->string('url',512);
            $t->text('encrypted_secret');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Callback configuration requires manual rollback.');
    }
};
