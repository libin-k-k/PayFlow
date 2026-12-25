<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_events', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('event_id', 64)->unique();
            $table->string('merchant_id', 36);
            $table->string('event_type', 64);
            $table->string('aggregate_type', 48);
            $table->string('aggregate_id', 36);
            $table->json('payload');
            $table->string('status', 24)->default('PENDING');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->foreign('merchant_id')->references('id')->on('merchants')->cascadeOnDelete();
            $table->index(['status', 'created_at']);
            $table->index(['merchant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_events');
    }
};
