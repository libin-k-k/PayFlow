<?php

namespace App\Modules\Platform\Application\Services;

use App\Models\AuditLog;
use App\Models\Dispute;
use App\Models\Merchant;
use App\Models\Payment;
use App\Models\ReconciliationRun;
use App\Models\Settlement;
use App\Models\User;
use App\Modules\Audit\Application\Services\AuditLogger;
use App\Shared\Exceptions\UpstreamRejectedException;
use App\Shared\Exceptions\UpstreamServiceUnavailableException;
use App\Shared\Infrastructure\InternalServiceClient;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Platform operations for the control panel. Every method here is reached only
 * through routes guarded by platform.* permissions.
 */
final class PlatformAdminService
{
    private const DEFAULT_PER_PAGE = 25;

    private const MAX_PER_PAGE = 100;

    public function __construct(
        private readonly InternalServiceClient $internal,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Pings each Go service with a signed request. Only a coarse status is returned,
     * never the internal address or the error text from the transport layer.
     *
     * @return list<array{service: string, status: string, checked_at: string}>
     */
    public function systemHealth(): array
    {
        $checkedAt = now()->toIso8601String();
        $rows = [[
            'service' => 'laravel-core',
            'status' => 'ONLINE',
            'checked_at' => $checkedAt,
        ]];

        foreach (['orchestrator' => 'payment-orchestrator', 'webhook' => 'webhook-engine', 'risk' => 'risk-engine'] as $key => $name) {
            try {
                $response = $this->internal->get($key, '/health');
                $status = $response['status'] === 200 ? 'ONLINE' : 'OFFLINE';
            } catch (UpstreamServiceUnavailableException) {
                $status = 'OFFLINE';
            }

            $rows[] = [
                'service' => $name,
                'status' => $status,
                'checked_at' => $checkedAt,
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    public function providerStatus(): array
    {
        return $this->ensureSuccess($this->internal->get('orchestrator', '/v1/providers/status'));
    }

    /**
     * @return array<string, mixed>
     */
    public function routingPlan(): array
    {
        return $this->ensureSuccess($this->internal->get('orchestrator', '/v1/providers/routing'));
    }

    /**
     * @return array<string, mixed>
     */
    public function webhookDeadLetters(): array
    {
        return $this->ensureSuccess($this->internal->get('webhook', '/v1/webhooks/dlq'));
    }

    /**
     * Replays a dead-lettered event. A DEAD_LETTERED or REJECTED outcome is a
     * normal replay result, so it is returned as data and not as an error.
     *
     * @return array<string, mixed>
     */
    public function replayWebhook(string $eventId, User $actor, ?string $requestId): array
    {
        $response = $this->internal->post('webhook', '/v1/webhooks/dlq/'.rawurlencode($eventId).'/replay');

        if (isset($response['body']['event_id'])) {
            $data = $response['body'];

            $this->audit->record(
                merchantId: null,
                actorUserId: $actor->id,
                action: 'webhook.dlq.replayed',
                resourceType: 'webhook_event',
                resourceId: $eventId,
                metadata: [
                    'result' => $data['status'] ?? null,
                    'attempts' => $data['attempts'] ?? null,
                ],
                requestId: $requestId,
            );

            return $data;
        }

        return $this->ensureSuccess($response);
    }

    /**
     * @return array<string, mixed>
     */
    public function evaluateRisk(array $payload): array
    {
        return $this->ensureSuccess($this->internal->post('risk', '/v1/evaluate', $payload));
    }

    /**
     * @param  array{status?: string|null, per_page?: int|string|null}  $filters
     */
    public function merchants(array $filters): LengthAwarePaginator
    {
        return Merchant::query()
            ->select(['id', 'code', 'business_name', 'status', 'kyc_status', 'currency', 'settlement_cycle', 'created_at'])
            ->when(
                isset($filters['status']) && $filters['status'] !== '',
                fn ($query) => $query->where('status', $filters['status']),
            )
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($this->perPage($filters));
    }

    /**
     * Changes merchant status in one transaction with its audit record. No
     * network call happens while the merchant row is locked.
     *
     * @return array<string, mixed>
     */
    public function updateMerchantStatus(string $merchantId, string $status, string $reason, User $actor, ?string $requestId): array
    {
        return DB::transaction(function () use ($merchantId, $status, $reason, $actor, $requestId): array {
            $merchant = Merchant::query()
                ->whereKey($merchantId)
                ->lockForUpdate()
                ->firstOrFail();

            $previous = $merchant->status;

            if ($previous !== $status) {
                $merchant->forceFill(['status' => $status])->save();

                $this->audit->record(
                    merchantId: $merchant->id,
                    actorUserId: $actor->id,
                    action: 'merchant.status.updated',
                    resourceType: 'merchant',
                    resourceId: $merchant->id,
                    metadata: [
                        'from' => $previous,
                        'to' => $status,
                        'reason' => $reason,
                    ],
                    requestId: $requestId,
                );
            }

            return $this->formatMerchant($merchant);
        });
    }

    /**
     * @param  array{status?: string|null, merchant_id?: string|null, per_page?: int|string|null}  $filters
     */
    public function payments(array $filters): LengthAwarePaginator
    {
        return Payment::query()
            ->select([
                'id', 'merchant_id', 'order_id', 'payment_reference', 'amount_minor', 'fee_minor',
                'currency', 'status', 'payment_method', 'provider_name', 'provider_reference',
                'captured_at', 'created_at',
            ])
            ->when(
                isset($filters['status']) && $filters['status'] !== '',
                fn ($query) => $query->where('status', $filters['status']),
            )
            ->when(
                isset($filters['merchant_id']) && $filters['merchant_id'] !== '',
                fn ($query) => $query->where('merchant_id', $filters['merchant_id']),
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($filters));
    }

    /**
     * @param  array{kyc_status?: string|null, per_page?: int|string|null}  $filters
     */
    public function kycMerchants(array $filters): LengthAwarePaginator
    {
        return Merchant::query()
            ->select(['id', 'code', 'business_name', 'status', 'kyc_status', 'currency', 'settlement_cycle', 'created_at'])
            ->when(
                isset($filters['kyc_status']) && $filters['kyc_status'] !== '',
                fn ($query) => $query->where('kyc_status', $filters['kyc_status']),
            )
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($this->perPage($filters));
    }

    /**
     * @return array<string, mixed>
     */
    public function updateMerchantKyc(string $merchantId, string $kycStatus, string $reason, User $actor, ?string $requestId): array
    {
        return DB::transaction(function () use ($merchantId, $kycStatus, $reason, $actor, $requestId): array {
            $merchant = Merchant::query()
                ->whereKey($merchantId)
                ->lockForUpdate()
                ->firstOrFail();

            $previous = $merchant->kyc_status;

            if ($previous !== $kycStatus) {
                $merchant->forceFill(['kyc_status' => $kycStatus])->save();

                $this->audit->record(
                    merchantId: $merchant->id,
                    actorUserId: $actor->id,
                    action: 'merchant.kyc.updated',
                    resourceType: 'merchant',
                    resourceId: $merchant->id,
                    metadata: [
                        'from' => $previous,
                        'to' => $kycStatus,
                        'reason' => $reason,
                    ],
                    requestId: $requestId,
                );
            }

            return $this->formatMerchant($merchant);
        });
    }

    /**
     * @param  array{status?: string|null, merchant_id?: string|null, per_page?: int|string|null}  $filters
     */
    public function settlements(array $filters): LengthAwarePaginator
    {
        return Settlement::query()
            ->when(
                isset($filters['status']) && $filters['status'] !== '',
                fn ($query) => $query->where('status', $filters['status']),
            )
            ->when(
                isset($filters['merchant_id']) && $filters['merchant_id'] !== '',
                fn ($query) => $query->where('merchant_id', $filters['merchant_id']),
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($filters));
    }

    /**
     * @param  array{status?: string|null, merchant_id?: string|null, per_page?: int|string|null}  $filters
     */
    public function reconciliationRuns(array $filters): LengthAwarePaginator
    {
        return ReconciliationRun::query()
            ->when(
                isset($filters['status']) && $filters['status'] !== '',
                fn ($query) => $query->where('status', $filters['status']),
            )
            ->when(
                isset($filters['merchant_id']) && $filters['merchant_id'] !== '',
                fn ($query) => $query->where('merchant_id', $filters['merchant_id']),
            )
            ->orderByDesc('executed_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($filters));
    }

    /**
     * @param  array{status?: string|null, merchant_id?: string|null, per_page?: int|string|null}  $filters
     */
    public function disputes(array $filters): LengthAwarePaginator
    {
        return Dispute::query()
            ->when(
                isset($filters['status']) && $filters['status'] !== '',
                fn ($query) => $query->where('status', $filters['status']),
            )
            ->when(
                isset($filters['merchant_id']) && $filters['merchant_id'] !== '',
                fn ($query) => $query->where('merchant_id', $filters['merchant_id']),
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($filters));
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveDispute(string $disputeId, string $status, ?string $evidenceNotes, User $actor, ?string $requestId): array
    {
        return DB::transaction(function () use ($disputeId, $status, $evidenceNotes, $actor, $requestId): array {
            $dispute = Dispute::query()
                ->whereKey($disputeId)
                ->lockForUpdate()
                ->firstOrFail();

            $isFinal = in_array($status, ['WON', 'LOST'], true);
            $dispute->forceFill([
                'status' => $status,
                'evidence_notes' => $evidenceNotes ?? $dispute->evidence_notes,
                'resolved_at' => $isFinal ? now() : $dispute->resolved_at,
            ])->save();

            $this->audit->record(
                merchantId: $dispute->merchant_id,
                actorUserId: $actor->id,
                action: 'dispute.updated',
                resourceType: 'dispute',
                resourceId: $dispute->id,
                metadata: ['status' => $dispute->status],
                requestId: $requestId,
            );

            return $this->formatDispute($dispute);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function formatSettlement(Settlement $settlement): array
    {
        return [
            'id' => $settlement->id,
            'merchant_id' => $settlement->merchant_id,
            'batch_reference' => $settlement->batch_reference,
            'gross_amount_minor' => $settlement->gross_amount_minor,
            'fee_amount_minor' => $settlement->fee_amount_minor,
            'net_amount_minor' => $settlement->net_amount_minor,
            'currency' => $settlement->currency,
            'status' => $settlement->status,
            'payout_reference' => $settlement->payout_reference,
            'settled_at' => $settlement->settled_at?->toIso8601String(),
            'created_at' => $settlement->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatReconciliationRun(ReconciliationRun $run): array
    {
        return [
            'id' => $run->id,
            'merchant_id' => $run->merchant_id,
            'provider_name' => $run->provider_name,
            'matched_count' => $run->matched_count,
            'mismatched_count' => $run->mismatched_count,
            'missing_in_provider_count' => $run->missing_in_provider_count,
            'missing_in_payflow_count' => $run->missing_in_payflow_count,
            'discrepancies' => $run->discrepancies,
            'status' => $run->status,
            'executed_at' => $run->executed_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatDispute(Dispute $dispute): array
    {
        return [
            'id' => $dispute->id,
            'merchant_id' => $dispute->merchant_id,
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

    /**
     * @param  array{action?: string|null, merchant_id?: string|null, per_page?: int|string|null}  $filters
     */
    public function auditLogs(array $filters): LengthAwarePaginator
    {
        return AuditLog::query()
            ->when(
                isset($filters['action']) && $filters['action'] !== '',
                fn ($query) => $query->where('action', $filters['action']),
            )
            ->when(
                isset($filters['merchant_id']) && $filters['merchant_id'] !== '',
                fn ($query) => $query->where('merchant_id', $filters['merchant_id']),
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($filters));
    }

    /**
     * @return array<string, mixed>
     */
    public function formatAuditLog(AuditLog $log): array
    {
        return [
            'id' => $log->id,
            'merchant_id' => $log->merchant_id,
            'actor_user_id' => $log->actor_user_id,
            'action' => $log->action,
            'resource_type' => $log->resource_type,
            'resource_id' => $log->resource_id,
            'metadata' => $log->metadata,
            'request_id' => $log->request_id,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatMerchant(Merchant $merchant): array
    {
        return [
            'id' => $merchant->id,
            'code' => $merchant->code,
            'business_name' => $merchant->business_name,
            'status' => $merchant->status,
            'kyc_status' => $merchant->kyc_status,
            'currency' => $merchant->currency,
            'settlement_cycle' => $merchant->settlement_cycle,
            'created_at' => $merchant->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatPaginator(LengthAwarePaginator $paginator, callable $formatItem): array
    {
        return [
            'items' => collect($paginator->items())->map($formatItem)->values()->all(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    /**
     * @param  array{body: array<string, mixed>, status: int}  $response
     * @return array<string, mixed>
     */
    private function ensureSuccess(array $response): array
    {
        if ($response['status'] >= 200 && $response['status'] < 300) {
            return $response['body'];
        }

        $code = is_string($response['body']['code'] ?? null) ? $response['body']['code'] : 'UPSTREAM_REJECTED';
        $message = is_string($response['body']['message'] ?? null)
            ? $response['body']['message']
            : 'The internal service rejected the request.';

        // Only 4xx responses are passed through. Anything else is reported as a bad gateway.
        $httpStatus = $response['status'] >= 400 && $response['status'] < 500 ? $response['status'] : 502;

        throw new UpstreamRejectedException($httpStatus, $code, $message);
    }

    /**
     * @param  array{per_page?: int|string|null}  $filters
     */
    private function perPage(array $filters): int
    {
        $requested = (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE);

        return max(1, min($requested, self::MAX_PER_PAGE));
    }
}
