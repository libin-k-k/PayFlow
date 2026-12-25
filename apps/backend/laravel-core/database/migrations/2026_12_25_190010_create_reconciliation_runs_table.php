<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconciliation_runs', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('merchant_id', 36);
            $table->string('provider_name', 48);
            $table->unsignedInteger('matched_count')->default(0);
            $table->unsignedInteger('mismatched_count')->default(0);
            $table->unsignedInteger('missing_in_provider_count')->default(0);
            $table->unsignedInteger('missing_in_payflow_count')->default(0);
            $table->json('discrepancies');
            $table->string('status', 32);
            $table->timestamp('executed_at')->useCurrent();
            $table->timestamps();

            $table->foreign('merchant_id')->references('id')->on('merchants')->cascadeOnDelete();
            $table->index(['merchant_id', 'executed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_runs');
    }
};
