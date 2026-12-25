<?php

namespace App\Modules\Settlements\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Settlements\Application\Handlers\CreateSettlementBatchHandler;
use App\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class SettlementController extends Controller
{
    public function createBatch(Request $request, CreateSettlementBatchHandler $handler): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');
        $merchant = $request->attributes->get('authenticated_merchant');

        try {
            $batch = $handler->handle($merchantId, (string) $merchant->currency);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'NO_ELIGIBLE_PAYMENTS') {
                return ApiResponse::error(
                    'NO_ELIGIBLE_PAYMENTS',
                    'There are no unsettled captured payments eligible for settlement.',
                    $request,
                    422,
                );
            }

            throw $e;
        }

        return ApiResponse::success($batch, $request, 201);
    }
}
