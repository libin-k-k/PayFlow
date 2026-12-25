<?php

namespace App\Modules\Audit\Application\Services;

use App\Models\AuditLog;
use Illuminate\Support\Str;

final class AuditLogger
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        ?string $merchantId,
        ?int $actorUserId,
        string $action,
        string $resourceType,
        string $resourceId,
        array $metadata = [],
        ?string $requestId = null,
    ): AuditLog {
        return AuditLog::query()->create([
            'id' => 'aud_'.Str::lower((string) Str::ulid()),
            'merchant_id' => $merchantId,
            'actor_user_id' => $actorUserId,
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'metadata' => $metadata,
            'request_id' => $requestId,
            'created_at' => now(),
        ]);
    }
}
