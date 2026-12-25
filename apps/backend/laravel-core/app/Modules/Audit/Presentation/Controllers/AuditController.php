<?php

namespace App\Modules\Audit\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $items = AuditLog::query()
            ->where('merchant_id', $merchantId)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'actor_user_id' => $log->actor_user_id,
                'action' => $log->action,
                'resource_type' => $log->resource_type,
                'resource_id' => $log->resource_id,
                'metadata' => $log->metadata,
                'request_id' => $log->request_id,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values();

        return ApiResponse::success(['items' => $items], $request);
    }
}
