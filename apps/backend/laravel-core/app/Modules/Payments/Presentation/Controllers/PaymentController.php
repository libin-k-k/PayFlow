<?php

namespace App\Modules\Payments\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentStatusHistory;
use App\Modules\Payments\Application\Commands\CreatePaymentCommand;
use App\Modules\Payments\Application\Commands\TransitionPaymentCommand;
use App\Modules\Payments\Application\Handlers\CreatePaymentHandler;
use App\Modules\Payments\Application\Handlers\TransitionPaymentHandler;
use App\Modules\Payments\Domain\Enums\PaymentStatus;
use App\Modules\Payments\Domain\Exceptions\InvalidPaymentTransitionException;
use App\Modules\Payments\Presentation\Requests\CreatePaymentRequest;
use App\Modules\Payments\Presentation\Requests\TransitionPaymentRequest;
use App\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class PaymentController extends Controller
{
    public function store(CreatePaymentRequest $request, CreatePaymentHandler $handler): JsonResponse
    {
        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128) {
            return ApiResponse::error(
                'IDEMPOTENCY_KEY_REQUIRED',
                'A valid Idempotency-Key header (1-128 chars) is required.',
                $request,
                400,
            );
        }

        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        try {
            $result = $handler->handle(new CreatePaymentCommand(
                merchantId: $merchantId,
                idempotencyKey: $idempotencyKey,
                orderId: (string) $request->validated('order_id'),
                paymentMethod: (string) $request->validated('payment_method'),
                providerName: (string) $request->validated('provider_name'),
            ));
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'IDEMPOTENCY_CONFLICT') {
                return ApiResponse::error(
                    'IDEMPOTENCY_CONFLICT',
                    'Idempotency-Key was already used with a different request payload.',
                    $request,
                    409,
                );
            }
            if ($e->getMessage() === 'ORDER_NOT_FOUND') {
                return ApiResponse::error(
                    'ORDER_NOT_FOUND',
                    'Order was not found for this merchant.',
                    $request,
                    404,
                );
            }

            throw $e;
        }

        $response = ApiResponse::success($result->data, $request, $result->httpStatus);
        if ($result->replayed) {
            $response->header('X-Idempotency-Replayed', 'true');
        }

        return $response;
    }

    public function show(Request $request, string $id, CreatePaymentHandler $formatter): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $payment = Payment::query()
            ->with('order:id,merchant_order_id')
            ->where('merchant_id', $merchantId)
            ->where('id', $id)
            ->first();

        if ($payment === null) {
            return ApiResponse::error(
                'PAYMENT_NOT_FOUND',
                'Payment was not found for this merchant.',
                $request,
                404,
            );
        }

        $history = PaymentStatusHistory::query()
            ->where('payment_id', $payment->id)
            ->orderBy('created_at')
            ->get()
            ->map(fn (PaymentStatusHistory $row) => [
                'from_status' => $row->from_status,
                'to_status' => $row->to_status,
                'reason' => $row->reason,
                'created_at' => $row->created_at?->toIso8601String(),
            ])
            ->values();

        return ApiResponse::success([
            ...$formatter->formatPayment($payment),
            'status_history' => $history,
        ], $request);
    }

    public function transition(
        TransitionPaymentRequest $request,
        string $id,
        TransitionPaymentHandler $handler,
    ): JsonResponse {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        try {
            $updated = $handler->handle(new TransitionPaymentCommand(
                merchantId: $merchantId,
                paymentId: $id,
                toStatus: PaymentStatus::from((string) $request->validated('status')),
                providerReference: $request->validated('provider_reference'),
                reason: $request->validated('reason'),
            ));
        } catch (InvalidPaymentTransitionException $e) {
            return ApiResponse::error(
                'INVALID_PAYMENT_TRANSITION',
                $e->getMessage(),
                $request,
                422,
            );
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'PAYMENT_NOT_FOUND') {
                return ApiResponse::error(
                    'PAYMENT_NOT_FOUND',
                    'Payment was not found for this merchant.',
                    $request,
                    404,
                );
            }

            throw $e;
        }

        return ApiResponse::success($updated, $request);
    }
}
