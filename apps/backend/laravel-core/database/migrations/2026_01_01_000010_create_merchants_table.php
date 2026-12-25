<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merchants', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('code', 64)->unique();
            $table->string('business_name', 160);
            $table->string('legal_name', 160);
            $table->string('email', 160);
            $table->string('status', 32)->default('ACTIVE');
            $table->string('kyc_status', 32)->default('VERIFIED');
            $table->char('currency', 3)->default('INR');
            $table->string('settlement_cycle', 32)->default('T+1');
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchants');
    }
};
