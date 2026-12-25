<?php

namespace App\Modules\Disputes\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Dispute;
use App\Models\Payment;
use App\Modules\Audit\Application\Services\AuditLogger;
use App\Modules\Payments\Domain\Enums\PaymentStatus;
use App\Shared\Infrastructure\OutboxService;
use App\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DisputeController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');

        $items = Dispute::query()
            ->where('merchant_id', $merchantId)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn (Dispute $dispute) => $this->formatDispute($dispute))
            ->values();

        return ApiResponse::success(['items' => $items], $request);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'payment_id' => ['required', 'string', 'max:36'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'evidence_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');
        $actorId = $request->user('api')?->id;
        $requestId = $request->attributes->get('request_id');

        $payment = Payment::query()
            ->where('merchant_id', $merchantId)
            ->where('id', $validated['payment_id'])
            ->first();

        if ($payment === null) {
            return ApiResponse::error('PAYMENT_NOT_FOUND', 'Payment was not found for this merchant.', $request, 404);
        }

        if ($payment->status !== PaymentStatus::CAPTURED->value) {
            return ApiResponse::error('PAYMENT_NOT_CAPTURED', 'Disputes can only be opened on captured payments.', $request, 422);
        }

        $dispute = DB::transaction(function () use ($merchantId, $actorId, $requestId, $payment, $validated): Dispute {
            $created = Dispute::query()->create([
                'id' => 'dsp_'.Str::lower((string) Str::ulid()),
                'merchant_id' => $merchantId,
                'payment_id' => $payment->id,
                'dispute_reference' => 'pf_dsp_'.Str::lower(Str::random(12)),
                'amount_minor' => $payment->amount_minor,
                'currency' => $payment->currency,
                'reason' => $validated['reason'],
                'status' => 'OPEN',
                'evidence_notes' => $validated['evidence_notes'] ?? null,
            ]);

            $this->audit->record(
                merchantId: $merchantId,
                actorUserId: $actorId,
                action: 'dispute.opened',
                resourceType: 'dispute',
                resourceId: $created->id,
                metadata: ['payment_id' => $payment->id, 'reason' => $created->reason],
                requestId: is_string($requestId) ? $requestId : null,
            );

            $this->outbox->record(
                merchantId: $merchantId,
                eventType: 'dispute.opened',
                aggregateType: 'dispute',
                aggregateId: $created->id,
                payload: $this->formatDispute($created),
            );

            return $created;
        });

        return ApiResponse::success($this->formatDispute($dispute), $request, 201);
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:UNDER_REVIEW,WON,LOST'],
            'evidence_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $merchantId = (string) $request->attributes->get('authenticated_merchant_id');
        $actorId = $request->user('api')?->id;
        $requestId = $request->attributes->get('request_id');

        $dispute = Dispute::query()
            ->where('merchant_id', $merchantId)
            ->where('id', $id)
            ->first();

        if ($dispute === null) {
            return ApiResponse::error('DISPUTE_NOT_FOUND', 'Dispute was not found for this merchant.', $request, 404);
        }

        DB::transaction(function () use ($dispute, $validated, $merchantId, $actorId, $requestId): void {
            $isFinal = in_array($validated['status'], ['WON', 'LOST'], true);

            $dispute->forceFill([
                'status' => $validated['status'],
                'evidence_notes' => $validated['evidence_notes'] ?? $dispute->evidence_notes,
                'resolved_at' => $isFinal ? now() : $dispute->resolved_at,
            ])->save();

            $this->audit->record(
                merchantId: $merchantId,
                actorUserId: $actorId,
                action: 'dispute.updated',
                resourceType: 'dispute',
                resourceId: $dispute->id,
                metadata: ['status' => $dispute->status],
                requestId: is_string($requestId) ? $requestId : null,
            );

            $this->outbox->record(
                merchantId: $merchantId,
                eventType: 'dispute.'.strtolower($dispute->status),
                aggregateType: 'dispute',
                aggregateId: $dispute->id,
                payload: $this->formatDispute($dispute),
            );
        });

        return ApiResponse::success($this->formatDispute($dispute), $request);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatDispute(Dispute $dispute): array
    {
        return [
            'id' => $dispute->id,
            'payment_id' => $dispute->payment_id,
            'dispute_reference' => $dispute->dispute_reference,
            'amount_minor' => $dispute->amount_minor,
            'currency' => $dispute->currency,
            'reason' => $dispute->reason,
            'status' => $dispute->status,
            'evidence_notes' => $dispute->evidence_notes,
            'resolved_at' => $dispute->resolved_at?->toIso8601String(),
            'created_at' => $dispute->created_at?->toIso8601String(),
        ];
    }
}
