<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_transactions', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('merchant_id', 36);
            $table->string('reference_type', 48);
            $table->string('reference_id', 36);
            $table->string('idempotency_key', 128)->unique();
            $table->string('description', 255)->nullable();
            $table->char('currency', 3)->default('INR');
            $table->timestamp('posted_at')->useCurrent();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('merchant_id')->references('id')->on('merchants')->cascadeOnDelete();
            $table->index(['merchant_id', 'posted_at']);
            $table->index(['reference_type', 'reference_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_transactions');
    }
};
