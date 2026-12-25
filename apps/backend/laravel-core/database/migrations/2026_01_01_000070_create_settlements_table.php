<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settlements', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('merchant_id', 36);
            $table->string('batch_reference', 80)->unique();
            $table->unsignedBigInteger('gross_amount_minor');
            $table->unsignedBigInteger('fee_amount_minor');
            $table->unsignedBigInteger('net_amount_minor');
            $table->char('currency', 3)->default('INR');
            $table->string('status', 32)->default('PENDING');
            $table->string('payout_reference', 100)->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->foreign('merchant_id')->references('id')->on('merchants')->cascadeOnDelete();
            $table->index(['merchant_id', 'created_at']);
            $table->index(['merchant_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlements');
    }
};
