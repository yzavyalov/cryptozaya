<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallets', function (Blueprint $table) {
            $table->string('storage_type', 16)
                ->default('hot')
                ->after('network');

            $table->index(
                ['user_id', 'storage_type'],
                'wallets_user_storage_type_index'
            );
        });
    }

    public function down(): void
    {
        if (DB::table('wallets')
            ->where('storage_type', 'cold')
            ->exists()) {
            throw new RuntimeException(
                'Cannot remove storage_type while cold wallets exist.'
            );
        }

        Schema::table('wallets', function (Blueprint $table) {
            $table->dropIndex(
                'wallets_user_storage_type_index'
            );

            $table->dropColumn('storage_type');
        });
    }
};
