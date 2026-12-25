<?php

namespace App\Shared\Infrastructure;

use App\Models\MerchantWebhookEndpoint;
use App\Models\OutboxEvent;
use App\Shared\Exceptions\UpstreamServiceUnavailableException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Relays committed outbox rows to the webhook engine.
 *
 * Rows are claimed in a short transaction. The HTTP call happens only after
 * that transaction commits, so a slow webhook engine never holds financial locks.
 */
final class OutboxDispatcher
{
    public function __construct(
        private readonly InternalServiceClient $internal,
    ) {}

    public function dispatchBatch(?int $limit = null): int
    {
        $claimed = $this->claim($limit ?? (int) config('payflow.outbox.batch_size', 50));

        foreach ($claimed as $event) {
            $this->publish($event);
        }

        return count($claimed);
    }

    /**
     * @return list<OutboxEvent>
     */
    private function claim(int $limit): array
    {
        $limit = max(1, min($limit, 100));
        $leaseSeconds = max(30, (int) config('payflow.outbox.lease_seconds', 120));
        $staleBefore = now()->subSeconds($leaseSeconds);

        return DB::transaction(function () use ($limit, $staleBefore): array {
            $query = OutboxEvent::query()
                ->where(function ($builder) use ($staleBefore): void {
                    $builder->where(function ($pending): void {
                        $pending->where('status', 'PENDING')
                            ->where(function ($ready): void {
                                $ready->whereNull('available_at')
                                    ->orWhere('available_at', '<=', now());
                            });
                    })->orWhere(function ($stale) use ($staleBefore): void {
                        $stale->where('status', 'PROCESSING')
                            ->where('claimed_at', '<=', $staleBefore);
                    });
                })
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit($limit);

            if (DB::connection()->getDriverName() === 'mysql') {
                $query->lock('FOR UPDATE SKIP LOCKED');
            } else {
                $query->lockForUpdate();
            }

            $events = $query->get();
            $claimedAt = now();

            foreach ($events as $event) {
                $event->forceFill([
                    'status' => 'PROCESSING',
                    'claimed_at' => $claimedAt,
                ])->save();
            }

            return $events->all();
        });
    }

    private function publish(OutboxEvent $event): void
    {
        $endpoint = MerchantWebhookEndpoint::query()
            ->where('merchant_id', $event->merchant_id)
            ->where('status', 'ACTIVE')
            ->first();

        if ($endpoint === null) {
            $this->releaseWithoutAttempt($event, 'merchant webhook endpoint is not configured');

            return;
        }

        try {
            $secret = Crypt::decryptString($endpoint->secret_encrypted);
        } catch (Throwable) {
            $this->markFailure($event, 'webhook secret could not be decrypted', permanent: true);

            return;
        }

        try {
            $response = $this->internal->post('webhook', '/v1/webhooks/dispatch', [
                'event_id' => $event->event_id,
                'merchant_id' => $event->merchant_id,
                'event_type' => $event->event_type,
                'target_url' => $endpoint->url,
                'secret' => $secret,
                'payload' => $event->payload,
            ]);
        } catch (UpstreamServiceUnavailableException) {
            $this->markFailure($event, 'webhook engine unavailable', permanent: false);

            return;
        }

        $status = $response['status'];
        if (in_array($status, [200, 202], true)) {
            $event->forceFill([
                'status' => 'PUBLISHED',
                'published_at' => now(),
                'claimed_at' => null,
                'available_at' => null,
                'last_error' => null,
            ])->save();

            Log::info('outbox event published', [
                'service' => 'laravel-core',
                'operation' => 'outbox_dispatch',
                'event_id' => $event->event_id,
                'merchant_id' => $event->merchant_id,
                'result' => 'PUBLISHED',
            ]);

            return;
        }

        $permanent = $status >= 400 && $status < 500 && $status !== 429;
        $this->markFailure($event, 'webhook engine returned status '.$status, $permanent);
    }

    private function releaseWithoutAttempt(OutboxEvent $event, string $reason): void
    {
        $event->forceFill([
            'status' => 'PENDING',
            'claimed_at' => null,
            'available_at' => now()->addSeconds(60),
            'last_error' => $reason,
        ])->save();
    }

    private function markFailure(OutboxEvent $event, string $reason, bool $permanent): void
    {
        $attempts = $event->attempts + 1;
        $maxAttempts = max(1, (int) config('payflow.outbox.max_attempts', 8));
        $dead = $permanent || $attempts >= $maxAttempts;

        $event->forceFill([
            'status' => $dead ? 'DEAD' : 'PENDING',
            'attempts' => $attempts,
            'claimed_at' => null,
            'available_at' => $dead ? null : now()->addSeconds($this->backoffSeconds($attempts)),
            'last_error' => mb_substr($reason, 0, 240),
        ])->save();

        Log::warning('outbox event dispatch failed', [
            'service' => 'laravel-core',
            'operation' => 'outbox_dispatch',
            'event_id' => $event->event_id,
            'merchant_id' => $event->merchant_id,
            'attempts' => $attempts,
            'result' => $dead ? 'DEAD' : 'RETRY',
        ]);
    }

    private function backoffSeconds(int $attempts): int
    {
        $base = max(0, (int) config('payflow.outbox.base_backoff_seconds', 5));
        $cap = max($base, (int) config('payflow.outbox.max_backoff_seconds', 300));
        $delay = $base * (2 ** max(0, $attempts - 1));

        return min($cap, $delay) + random_int(0, 3);
    }
}
