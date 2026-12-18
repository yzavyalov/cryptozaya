<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('users', function(Blueprint $table) {
        $table->unsignedTinyInteger('security_failures')->default(0);
        $table->unsignedBigInteger('security_locked_until')->default(0);
        $table->unsignedTinyInteger('security_question_id')->nullable();
    }); }
    public function down(): void { throw new RuntimeException('Security state rollback requires manual review.'); }
};
