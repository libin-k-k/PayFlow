<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\MerchantWebhookEndpoint;
use App\Models\OutboxEvent;
use App\Shared\Infrastructure\OutboxDispatcher;
use App\Shared\Infrastructure\OutboxService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OutboxDispatchTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'core_test_secret_0123456789abcdef0123';

    private const WEBHOOK_SECRET = 'whsec_test_secret_value_123456';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        config([
            'payflow.internal.laravel_secret' => self::SECRET,
            'payflow.internal.services.webhook' => 'http://webhook.test',
            'payflow.outbox.max_attempts' => 2,
            'payflow.outbox.base_backoff_seconds' => 0,
            'payflow.outbox.max_backoff_seconds' => 0,
        ]);
    }

    public function test_pending_event_is_published_after_webhook_engine_accepts_it(): void
    {
        $event = $this->recordEvent();
        $this->configureEndpoint($event->merchant_id);

        Http::fake([
            'webhook.test/*' => Http::response([
                'event_id' => $event->event_id,
                'status' => 'ACCEPTED',
            ], 202),
        ]);

        $this->artisan('payflow:outbox-dispatch')->assertSuccessful();

        $this->assertDatabaseHas('outbox_events', [
            'id' => $event->id,
            'status' => 'PUBLISHED',
        ]);

        Http::assertSent(function (HttpRequest $request) use ($event): bool {
            $body = $request->data();

            return $request->url() === 'http://webhook.test/v1/webhooks/dispatch'
                && $request->hasHeader('X-PayFlow-Service-Signature')
                && ($body['event_id'] ?? null) === $event->event_id
                && ($body['target_url'] ?? null) === 'https://hooks.acme.test/payflow'
                && ($body['secret'] ?? null) === self::WEBHOOK_SECRET;
        });
    }

    public function test_published_event_is_not_dispatched_again(): void
    {
        $event = $this->recordEvent();
        $this->configureEndpoint($event->merchant_id);

        Http::fake([
            'webhook.test/*' => Http::response(['status' => 'ACCEPTED'], 202),
        ]);

        app(OutboxDispatcher::class)->dispatchBatch();
        app(OutboxDispatcher::class)->dispatchBatch();

        Http::assertSentCount(1);
        $this->assertSame('PUBLISHED', $event->fresh()->status);
    }

    public function test_unavailable_webhook_engine_schedules_a_retry(): void
    {
        $event = $this->recordEvent();
        $this->configureEndpoint($event->merchant_id);

        Http::fake([
            'webhook.test/*' => Http::response(['code' => 'UNAVAILABLE'], 503),
        ]);

        app(OutboxDispatcher::class)->dispatchBatch();

        $fresh = $event->fresh();
        $this->assertSame('PENDING', $fresh->status);
        $this->assertSame(1, $fresh->attempts);
        $this->assertNotNull($fresh->available_at);
        $this->assertSame('webhook engine returned status 503', $fresh->last_error);
    }

    public function test_exhausted_retries_move_the_event_to_dead(): void
    {
        $event = $this->recordEvent();
        $this->configureEndpoint($event->merchant_id);
        $event->forceFill(['attempts' => 1])->save();

        Http::fake([
            'webhook.test/*' => Http::response(['code' => 'UNAVAILABLE'], 503),
        ]);

        app(OutboxDispatcher::class)->dispatchBatch();

        $this->assertSame('DEAD', $event->fresh()->status);
        $this->assertSame(2, $event->fresh()->attempts);
    }

    public function test_missing_endpoint_does_not_call_the_webhook_engine(): void
    {
        $event = $this->recordEvent();

        Http::fake();

        app(OutboxDispatcher::class)->dispatchBatch();

        Http::assertNothingSent();
        $fresh = $event->fresh();
        $this->assertSame('PENDING', $fresh->status);
        $this->assertSame(0, $fresh->attempts);
        $this->assertSame('merchant webhook endpoint is not configured', $fresh->last_error);
    }

    public function test_stale_processing_claim_is_recovered(): void
    {
        $event = $this->recordEvent();
        $this->configureEndpoint($event->merchant_id);
        $event->forceFill([
            'status' => 'PROCESSING',
            'claimed_at' => now()->subMinutes(10),
        ])->save();

        Http::fake([
            'webhook.test/*' => Http::response(['status' => 'ACCEPTED'], 202),
        ]);

        app(OutboxDispatcher::class)->dispatchBatch();

        $this->assertSame('PUBLISHED', $event->fresh()->status);
    }

    private function recordEvent(): OutboxEvent
    {
        $merchant = Merchant::query()->where('code', 'mch_acme_01')->firstOrFail();

        return app(OutboxService::class)->record(
            merchantId: $merchant->id,
            eventType: 'payment.captured',
            aggregateType: 'payment',
            aggregateId: 'pay_outbox_01',
            payload: ['payment_id' => 'pay_outbox_01', 'amount_minor' => 10050],
        );
    }

    private function configureEndpoint(string $merchantId): void
    {
        MerchantWebhookEndpoint::query()->create([
            'id' => 'mwe_test_acme',
            'merchant_id' => $merchantId,
            'url' => 'https://hooks.acme.test/payflow',
            'secret_encrypted' => Crypt::encryptString(self::WEBHOOK_SECRET),
            'status' => 'ACTIVE',
        ]);
    }
}
