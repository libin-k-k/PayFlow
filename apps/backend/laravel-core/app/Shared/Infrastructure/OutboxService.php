<?php

namespace App\Shared\Infrastructure;

use App\Models\OutboxEvent;
use Illuminate\Support\Str;

final class OutboxService
{
    /**
     * Record an outbox event inside the caller's active database transaction.
     *
     * @param  array<string, mixed>  $payload
     */
    public function record(
        string $merchantId,
        string $eventType,
        string $aggregateType,
        string $aggregateId,
        array $payload,
    ): OutboxEvent {
        $ulid = Str::lower((string) Str::ulid());

        return OutboxEvent::query()->create([
            'id' => 'obx_'.$ulid,
            'event_id' => 'evt_'.$ulid,
            'merchant_id' => $merchantId,
            'event_type' => $eventType,
            'aggregate_type' => $aggregateType,
            'aggregate_id' => $aggregateId,
            'payload' => $payload,
            'status' => 'PENDING',
            'attempts' => 0,
        ]);
    }
}
