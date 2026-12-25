<?php

namespace App\Modules\Reconciliation\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ReconciliationRun;
use App\Modules\Reconciliation\Application\Handlers\RunReconciliationHandler;
use App\Modules\Reconciliation\Presentation\Requests\RunReconciliationRequest;
use App\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReconciliationController extends Controller
{
    public function index(Request $request, RunReconciliationHandler $formatter): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $items = ReconciliationRun::query()
            ->where('merchant_id', $merchantId)
            ->orderByDesc('executed_at')
            ->limit(50)
            ->get()
            ->map(fn (ReconciliationRun $run) => $formatter->formatRun($run))
            ->values();

        return ApiResponse::success(['items' => $items], $request);
    }

    public function store(RunReconciliationRequest $request, RunReconciliationHandler $handler): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $result = $handler->handle(
            merchantId: $merchantId,
            providerName: (string) $request->validated('provider_name'),
            providerRecords: $request->validated('records'),
        );

        return ApiResponse::success($result, $request, 201);
    }
}
