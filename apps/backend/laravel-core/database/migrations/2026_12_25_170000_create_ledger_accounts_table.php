<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_accounts', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('merchant_id', 36)->nullable();
            $table->string('scope_key', 48);
            $table->string('code', 48);
            $table->string('name', 120);
            $table->string('account_type', 24);
            $table->char('currency', 3)->default('INR');
            $table->timestamps();

            $table->foreign('merchant_id')->references('id')->on('merchants')->cascadeOnDelete();
            $table->unique(['scope_key', 'code', 'currency']);
            $table->index(['merchant_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_accounts');
    }
};
