<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('merchant_ledger_checkpoints',function(Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('merchant_id')->constrained('merchants')->restrictOnDelete();
            $t->foreignId('wallet_id')->constrained('merchant_wallets')->restrictOnDelete();
            $t->string('network',16); $t->string('address',42); $t->unsignedTinyInteger('wallet_role');
            $t->string('kind',16); $t->string('state',16)->default('pending'); $t->char('active_key',64)->nullable()->unique();
            $t->unsignedBigInteger('block_number')->nullable(); $t->char('block_hash',64)->nullable();
            $t->string('method',32)->nullable(); $t->json('observed_units')->nullable(); $t->json('comparison')->nullable();
            $t->timestamp('observed_at')->nullable(); $t->timestamp('approved_at')->nullable(); $t->timestamps();
            $t->index(['network','state','id'],'mlc_network_state_idx'); $t->index(['wallet_id','block_number'],'mlc_wallet_block_idx');
        });
        Schema::create('merchant_ledger_openings',function(Blueprint $t) {
            $t->foreignId('wallet_id')->primary()->constrained('merchant_wallets')->restrictOnDelete();
            $t->foreignId('merchant_id')->constrained('merchants')->restrictOnDelete();
            $t->uuid('checkpoint_id')->unique(); $t->foreign('checkpoint_id')->references('id')->on('merchant_ledger_checkpoints')->restrictOnDelete();
            $t->string('network',16); $t->string('address',42); $t->unsignedTinyInteger('wallet_role');
            $t->unsignedBigInteger('block_number'); $t->char('block_hash',64); $t->string('method',32); $t->json('opening_units');
            $t->timestamps(); $t->index(['merchant_id','network'],'mlo_merchant_idx');
        });
        Schema::create('merchant_ledger_entries',function(Blueprint $t) {
            $t->id();
            $t->foreignId('wallet_id')->constrained('merchant_ledger_openings','wallet_id')->restrictOnDelete();
            $t->foreignId('merchant_id')->constrained('merchants')->restrictOnDelete();
            $t->string('network',16); $t->string('asset',8); $t->string('direction',8);
            $t->string('component',16); $t->string('classification',24);
            $t->string('source_type',16); $t->string('source_id',64);
            $t->char('tx_hash',64); $t->unsignedBigInteger('block_number'); $t->char('block_hash',64);
            $t->string('amount_units',78); $t->char('fingerprint',64); $t->timestamps();
            $t->unique(['source_type','source_id','component'],'mle_source_unique');
            $t->index(['wallet_id','asset','block_number'],'mle_wallet_block_idx');
        });
        Schema::create('merchant_ledger_outgoing_proofs',function(Blueprint $t) {
            $t->uuid('id')->primary(); $t->foreign('id')->references('id')->on('outgoing_transfer_attempts')->restrictOnDelete();
            $t->foreignId('wallet_id')->constrained('merchant_ledger_openings','wallet_id')->restrictOnDelete();
            $t->string('network',16); $t->char('tx_hash',64); $t->string('status',16);
            $t->unsignedBigInteger('block_number'); $t->char('block_hash',64); $t->string('fee_units',78); $t->boolean('in_opening');
            $t->char('fingerprint',64); $t->timestamps();
        });
        Schema::table('merchant_payout_reservations',function(Blueprint $t) {
            $t->uuid('outgoing_transfer_id')->nullable()->unique('mpr_outgoing_unique');
            $t->foreign('outgoing_transfer_id','mpr_outgoing_fk')->references('id')->on('outgoing_transfer_attempts')->restrictOnDelete();
            $t->timestamp('settled_at')->nullable();
        });
    }
    public function down(): void { throw new RuntimeException('Financial ledger records must be preserved.'); }
};
