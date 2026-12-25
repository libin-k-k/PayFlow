<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('merchant_id', 36);
            $table->string('order_id', 36);
            $table->string('payment_reference', 80)->unique();
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('fee_minor')->default(0);
            $table->char('currency', 3)->default('INR');
            $table->string('status', 32)->default('CREATED');
            $table->string('payment_method', 32);
            $table->string('provider_name', 48);
            $table->string('provider_reference', 100)->nullable();
            $table->timestamp('captured_at')->nullable();
            $table->timestamps();

            $table->foreign('merchant_id')->references('id')->on('merchants')->cascadeOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->index(['merchant_id', 'created_at']);
            $table->index(['merchant_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
