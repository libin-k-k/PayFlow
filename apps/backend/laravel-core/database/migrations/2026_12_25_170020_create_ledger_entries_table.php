<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('ledger_transaction_id', 36);
            $table->string('ledger_account_id', 36);
            $table->string('merchant_id', 36);
            $table->string('direction', 16);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3)->default('INR');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('ledger_transaction_id')->references('id')->on('ledger_transactions')->cascadeOnDelete();
            $table->foreign('ledger_account_id')->references('id')->on('ledger_accounts')->cascadeOnDelete();
            $table->foreign('merchant_id')->references('id')->on('merchants')->cascadeOnDelete();
            $table->index(['ledger_account_id', 'created_at']);
            $table->index(['merchant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
