<?php

namespace App\Modules\Platform\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Platform\Application\Services\PlatformAdminService;
use App\Modules\Platform\Presentation\Requests\EvaluateRiskRequest;
use App\Modules\Platform\Presentation\Requests\UpdateMerchantStatusRequest;
use App\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlatformAdminController extends Controller
{
    private const EVENT_ID_PATTERN = '/^[A-Za-z0-9_.:-]{1,36}$/';

    public function __construct(
        private readonly PlatformAdminService $admin,
    ) {}

    public function systemHealth(Request $request): JsonResponse
    {
        return ApiResponse::success(['services' => $this->admin->systemHealth()], $request);
    }

    public function providerStatus(Request $request): JsonResponse
    {
        return ApiResponse::success($this->admin->providerStatus(), $request);
    }

    public function routingPlan(Request $request): JsonResponse
    {
        return ApiResponse::success($this->admin->routingPlan(), $request);
    }

    public function webhookDeadLetters(Request $request): JsonResponse
    {
        return ApiResponse::success($this->admin->webhookDeadLetters(), $request);
    }

    public function replayWebhook(Request $request, string $eventId): JsonResponse
    {
        if (preg_match(self::EVENT_ID_PATTERN, $eventId) !== 1) {
            return ApiResponse::error(
                'VALIDATION_ERROR',
                'The event id format is invalid.',
                $request,
                422,
            );
        }

        $data = $this->admin->replayWebhook($eventId, $this->actor($request), $this->requestId($request));

        return ApiResponse::success($data, $request);
    }

    public function evaluateRisk(EvaluateRiskRequest $request): JsonResponse
    {
        return ApiResponse::success($this->admin->evaluateRisk($request->validated()), $request);
    }

    public function merchants(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['ACTIVE', 'SUSPENDED'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->admin->merchants($filters);

        return ApiResponse::success(
            $this->admin->formatPaginator($page, fn ($merchant) => $this->admin->formatMerchant($merchant)),
            $request,
        );
    }

    public function updateMerchantStatus(UpdateMerchantStatusRequest $request, string $id): JsonResponse
    {
        $validated = $request->validated();

        $merchant = $this->admin->updateMerchantStatus(
            merchantId: $id,
            status: $validated['status'],
            reason: $validated['reason'],
            actor: $this->actor($request),
            requestId: $this->requestId($request),
        );

        return ApiResponse::success($merchant, $request);
    }

    public function payments(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'max:32'],
            'merchant_id' => ['nullable', 'string', 'max:36'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->admin->payments($filters);

        return ApiResponse::success(
            $this->admin->formatPaginator($page, fn ($payment) => [
                'id' => $payment->id,
                'merchant_id' => $payment->merchant_id,
                'order_id' => $payment->order_id,
                'payment_reference' => $payment->payment_reference,
                'amount_minor' => $payment->amount_minor,
                'fee_minor' => $payment->fee_minor,
                'currency' => $payment->currency,
                'status' => $payment->status,
                'payment_method' => $payment->payment_method,
                'provider_name' => $payment->provider_name,
                'provider_reference' => $payment->provider_reference,
                'captured_at' => $payment->captured_at?->toIso8601String(),
                'created_at' => $payment->created_at?->toIso8601String(),
            ]),
            $request,
        );
    }

    public function kycMerchants(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'kyc_status' => ['nullable', Rule::in(['PENDING', 'UNDER_REVIEW', 'VERIFIED', 'REJECTED'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->admin->kycMerchants($filters);

        return ApiResponse::success(
            $this->admin->formatPaginator($page, fn ($merchant) => $this->admin->formatMerchant($merchant)),
            $request,
        );
    }

    public function updateMerchantKyc(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'kyc_status' => ['required', 'string', Rule::in(['PENDING', 'UNDER_REVIEW', 'VERIFIED', 'REJECTED'])],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $merchant = $this->admin->updateMerchantKyc(
            merchantId: $id,
            kycStatus: $validated['kyc_status'],
            reason: $validated['reason'],
            actor: $this->actor($request),
            requestId: $this->requestId($request),
        );

        return ApiResponse::success($merchant, $request);
    }

    public function settlements(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'max:32'],
            'merchant_id' => ['nullable', 'string', 'max:36'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->admin->settlements($filters);

        return ApiResponse::success(
            $this->admin->formatPaginator($page, fn ($settlement) => $this->admin->formatSettlement($settlement)),
            $request,
        );
    }

    public function reconciliationRuns(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'max:32'],
            'merchant_id' => ['nullable', 'string', 'max:36'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->admin->reconciliationRuns($filters);

        return ApiResponse::success(
            $this->admin->formatPaginator($page, fn ($run) => $this->admin->formatReconciliationRun($run)),
            $request,
        );
    }

    public function disputes(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'max:32'],
            'merchant_id' => ['nullable', 'string', 'max:36'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->admin->disputes($filters);

        return ApiResponse::success(
            $this->admin->formatPaginator($page, fn ($dispute) => $this->admin->formatDispute($dispute)),
            $request,
        );
    }

    public function resolveDispute(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(['UNDER_REVIEW', 'WON', 'LOST'])],
            'evidence_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $dispute = $this->admin->resolveDispute(
            disputeId: $id,
            status: $validated['status'],
            evidenceNotes: $validated['evidence_notes'] ?? null,
            actor: $this->actor($request),
            requestId: $this->requestId($request),
        );

        return ApiResponse::success($dispute, $request);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'action' => ['nullable', 'string', 'max:80'],
            'merchant_id' => ['nullable', 'string', 'max:36'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->admin->auditLogs($filters);

        return ApiResponse::success(
            $this->admin->formatPaginator($page, fn ($log) => $this->admin->formatAuditLog($log)),
            $request,
        );
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user('api');

        return $user;
    }

    private function requestId(Request $request): ?string
    {
        $requestId = $request->attributes->get('request_id');

        return is_string($requestId) ? $requestId : null;
    }
}
