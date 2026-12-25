<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merchant_webhook_endpoints', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('merchant_id', 36)->unique();
            $table->string('url', 500);
            $table->text('secret_encrypted');
            $table->string('status', 24)->default('ACTIVE');
            $table->timestamps();

            $table->foreign('merchant_id')->references('id')->on('merchants')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_webhook_endpoints');
    }
};
