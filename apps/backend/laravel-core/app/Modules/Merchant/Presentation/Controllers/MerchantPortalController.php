<?php

namespace App\Modules\Merchant\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Settlement;
use App\Modules\Merchant\Application\Commands\CreateApiKeyCommand;
use App\Modules\Merchant\Application\Commands\UpdateMerchantProfileCommand;
use App\Modules\Merchant\Application\Handlers\CreateApiKeyHandler;
use App\Modules\Merchant\Application\Handlers\UpdateMerchantProfileHandler;
use App\Modules\Merchant\Presentation\Requests\CreateApiKeyRequest;
use App\Modules\Merchant\Presentation\Requests\UpdateMerchantProfileRequest;
use App\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MerchantPortalController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');
        $merchant = $request->attributes->get('authenticated_merchant');

        $capturedPayments = Payment::query()
            ->where('merchant_id', $merchantId)
            ->where('status', 'CAPTURED');

        $grossVolumeMinor = (int) (clone $capturedPayments)->sum('amount_minor');
        $capturedCount = (int) (clone $capturedPayments)->count();
        $totalPaymentsCount = (int) Payment::query()
            ->where('merchant_id', $merchantId)
            ->count();

        $pendingSettlementMinor = (int) Settlement::query()
            ->where('merchant_id', $merchantId)
            ->whereIn('status', ['PENDING', 'PROCESSING'])
            ->sum('net_amount_minor');

        $successRateBps = $totalPaymentsCount > 0
            ? (int) round(($capturedCount / $totalPaymentsCount) * 10000)
            : 0;

        $recentPayments = Payment::query()
            ->with('order:id,merchant_order_id,customer_email,description')
            ->where('merchant_id', $merchantId)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(fn (Payment $payment) => $this->formatPayment($payment))
            ->values();

        return ApiResponse::success([
            'currency' => $merchant->currency,
            'metrics' => [
                'gross_volume_minor' => $grossVolumeMinor,
                'captured_payments_count' => $capturedCount,
                'total_payments_count' => $totalPaymentsCount,
                'pending_settlement_minor' => $pendingSettlementMinor,
                'success_rate_bps' => $successRateBps,
            ],
            'recent_payments' => $recentPayments,
        ], $request);
    }

    public function payments(Request $request): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');
        $status = $request->query('status');

        $query = Payment::query()
            ->with('order:id,merchant_order_id,customer_email,description')
            ->where('merchant_id', $merchantId)
            ->orderByDesc('created_at');

        if (is_string($status) && $status !== '' && strtoupper($status) !== 'ALL') {
            $query->where('status', strtoupper($status));
        }

        $items = $query->limit(50)->get()->map(fn (Payment $payment) => $this->formatPayment($payment))->values();

        return ApiResponse::success(['items' => $items], $request);
    }

    public function orders(Request $request): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $items = Order::query()
            ->where('merchant_id', $merchantId)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn (Order $order) => [
                'id' => $order->id,
                'merchant_order_id' => $order->merchant_order_id,
                'amount_minor' => $order->amount_minor,
                'currency' => $order->currency,
                'status' => $order->status,
                'customer_email' => $order->customer_email,
                'description' => $order->description,
                'created_at' => $order->created_at?->toIso8601String(),
            ])
            ->values();

        return ApiResponse::success(['items' => $items], $request);
    }

    public function settlements(Request $request): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $items = Settlement::query()
            ->where('merchant_id', $merchantId)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn (Settlement $settlement) => [
                'id' => $settlement->id,
                'batch_reference' => $settlement->batch_reference,
                'gross_amount_minor' => $settlement->gross_amount_minor,
                'fee_amount_minor' => $settlement->fee_amount_minor,
                'net_amount_minor' => $settlement->net_amount_minor,
                'currency' => $settlement->currency,
                'status' => $settlement->status,
                'payout_reference' => $settlement->payout_reference,
                'settled_at' => $settlement->settled_at?->toIso8601String(),
                'created_at' => $settlement->created_at?->toIso8601String(),
            ])
            ->values();

        return ApiResponse::success(['items' => $items], $request);
    }

    public function apiKeys(Request $request): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $items = ApiKey::query()
            ->where('merchant_id', $merchantId)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (ApiKey $key) => [
                'id' => $key->id,
                'name' => $key->name,
                'mode' => $key->mode,
                'key_prefix' => $key->key_prefix,
                'status' => $key->status,
                'last_used_at' => $key->last_used_at?->toIso8601String(),
                'revoked_at' => $key->revoked_at?->toIso8601String(),
                'created_at' => $key->created_at?->toIso8601String(),
            ])
            ->values();

        return ApiResponse::success(['items' => $items], $request);
    }

    public function createApiKey(CreateApiKeyRequest $request, CreateApiKeyHandler $handler): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $result = $handler->handle(new CreateApiKeyCommand(
            merchantId: $merchantId,
            name: (string) $request->validated('name'),
            mode: (string) $request->validated('mode'),
        ));

        return ApiResponse::success($result, $request, 201);
    }

    public function revokeApiKey(Request $request, string $id): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $key = ApiKey::query()
            ->where('merchant_id', $merchantId)
            ->where('id', $id)
            ->first();

        if ($key === null) {
            return ApiResponse::error(
                'API_KEY_NOT_FOUND',
                'API key was not found for this merchant.',
                $request,
                404,
            );
        }

        if ($key->status === 'REVOKED') {
            return ApiResponse::error(
                'API_KEY_ALREADY_REVOKED',
                'This API key is already revoked.',
                $request,
                409,
            );
        }

        $key->forceFill([
            'status' => 'REVOKED',
            'revoked_at' => now(),
        ])->save();

        return ApiResponse::success([
            'id' => $key->id,
            'name' => $key->name,
            'mode' => $key->mode,
            'key_prefix' => $key->key_prefix,
            'status' => $key->status,
            'revoked_at' => $key->revoked_at?->toIso8601String(),
        ], $request);
    }

    public function profile(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('authenticated_merchant');

        return ApiResponse::success([
            'id' => $merchant->id,
            'code' => $merchant->code,
            'business_name' => $merchant->business_name,
            'legal_name' => $merchant->legal_name,
            'email' => $merchant->email,
            'status' => $merchant->status,
            'kyc_status' => $merchant->kyc_status,
            'currency' => $merchant->currency,
            'settlement_cycle' => $merchant->settlement_cycle,
            'updated_at' => $merchant->updated_at?->toIso8601String(),
        ], $request);
    }

    public function updateProfile(
        UpdateMerchantProfileRequest $request,
        UpdateMerchantProfileHandler $handler,
    ): JsonResponse {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $result = $handler->handle(new UpdateMerchantProfileCommand(
            merchantId: $merchantId,
            businessName: (string) $request->validated('business_name'),
            email: (string) $request->validated('email'),
        ));

        return ApiResponse::success($result, $request);
    }

    private function formatPayment(Payment $payment): array
    {
        return [
            'id' => $payment->id,
            'payment_reference' => $payment->payment_reference,
            'order_id' => $payment->order_id,
            'merchant_order_id' => $payment->order?->merchant_order_id,
            'customer_email' => $payment->order?->customer_email,
            'description' => $payment->order?->description,
            'amount_minor' => $payment->amount_minor,
            'fee_minor' => $payment->fee_minor,
            'currency' => $payment->currency,
            'status' => $payment->status,
            'payment_method' => $payment->payment_method,
            'provider_name' => $payment->provider_name,
            'provider_reference' => $payment->provider_reference,
            'captured_at' => $payment->captured_at?->toIso8601String(),
            'created_at' => $payment->created_at?->toIso8601String(),
        ];
    }
}
