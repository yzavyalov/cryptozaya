<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('crypto_scan_boundaries', function(Blueprint $table) {
            $table->string('network',16)->primary();
            $table->unsignedBigInteger('first_credit_block');
            $table->timestamps();
        });
    }
    public function down(): void { throw new RuntimeException('Boundary rollback requires manual review'); }
};
