<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settlement_items', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('settlement_id', 36);
            $table->string('merchant_id', 36);
            $table->string('payment_id', 36)->unique();
            $table->unsignedBigInteger('gross_amount_minor');
            $table->unsignedBigInteger('fee_amount_minor');
            $table->unsignedBigInteger('refunded_amount_minor')->default(0);
            $table->unsignedBigInteger('net_amount_minor');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('settlement_id')->references('id')->on('settlements')->cascadeOnDelete();
            $table->foreign('merchant_id')->references('id')->on('merchants')->cascadeOnDelete();
            $table->foreign('payment_id')->references('id')->on('payments')->cascadeOnDelete();
            $table->index(['settlement_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlement_items');
    }
};
