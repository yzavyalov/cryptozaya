<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('merchant_deposit_requests',function(Blueprint $t){
            $t->char('checkout_token_hash',64)->nullable()->unique('mdr_checkout_hash_unique');
            $t->text('checkout_token_cipher')->nullable();
            $t->timestamp('checkout_access_until')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve issued checkout access records.');
    }
};
