<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->timestamp('available_at')->nullable()->after('attempts');
            $table->timestamp('claimed_at')->nullable()->after('available_at');
            $table->string('last_error', 240)->nullable()->after('claimed_at');
            $table->index(['status', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->dropIndex(['status', 'available_at']);
            $table->dropColumn(['available_at', 'claimed_at', 'last_error']);
        });
    }
};
