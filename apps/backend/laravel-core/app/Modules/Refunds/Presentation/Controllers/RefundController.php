<?php

namespace App\Modules\Refunds\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Refund;
use App\Modules\Refunds\Application\Commands\CreateRefundCommand;
use App\Modules\Refunds\Application\Handlers\CreateRefundHandler;
use App\Modules\Refunds\Presentation\Requests\CreateRefundRequest;
use App\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class RefundController extends Controller
{
    public function index(Request $request, CreateRefundHandler $formatter): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $items = Refund::query()
            ->where('merchant_id', $merchantId)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn (Refund $refund) => $formatter->formatRefund($refund))
            ->values();

        return ApiResponse::success(['items' => $items], $request);
    }

    public function store(CreateRefundRequest $request, CreateRefundHandler $handler): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        try {
            $refund = $handler->handle(new CreateRefundCommand(
                merchantId: $merchantId,
                paymentId: (string) $request->validated('payment_id'),
                amountMinor: (int) $request->validated('amount_minor'),
                reason: $request->validated('reason'),
            ));
        } catch (RuntimeException $e) {
            return match ($e->getMessage()) {
                'PAYMENT_NOT_FOUND' => ApiResponse::error(
                    'PAYMENT_NOT_FOUND',
                    'Payment was not found for this merchant.',
                    $request,
                    404,
                ),
                'PAYMENT_NOT_CAPTURED' => ApiResponse::error(
                    'PAYMENT_NOT_CAPTURED',
                    'Only captured payments can be refunded.',
                    $request,
                    422,
                ),
                'REFUND_AMOUNT_EXCEEDS_AVAILABLE' => ApiResponse::error(
                    'REFUND_AMOUNT_EXCEEDS_AVAILABLE',
                    'Refund amount exceeds the remaining refundable balance for this payment.',
                    $request,
                    422,
                ),
                default => throw $e,
            };
        }

        return ApiResponse::success($refund, $request, 201);
    }
}
