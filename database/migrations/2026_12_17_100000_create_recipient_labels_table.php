<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('recipient_labels', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id');
            $t->char('recipient_key', 64); $t->string('label', 100);
            $t->timestamps(); $t->unique(['user_id','recipient_key'], 'recipient_user_key_unique');
        });
    }
    public function down(): void { throw new RuntimeException('Preserve recipient labels'); }
};
