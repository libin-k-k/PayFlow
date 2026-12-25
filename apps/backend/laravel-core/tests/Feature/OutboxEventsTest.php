<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OutboxEventsTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_capture_and_refund_record_transactional_outbox_events(): void
    {
        $this->seed(DatabaseSeeder::class);

        $token = (string) $this->postJson('/api/v1/auth/login', [
            'email' => 'merchant@acme.test',
            'password' => 'PayFlow@2026',
        ])->assertOk()->json('data.token');

        $orderId = (string) $this->withToken($token)
            ->postJson('/api/v1/merchant/orders', [
                'merchant_order_id' => 'ORD-OUTBOX-001',
                'amount_minor' => 50000,
                'currency' => 'INR',
            ])
            ->assertCreated()
            ->json('data.id');

        $paymentId = (string) $this->withToken($token)
            ->withHeader('Idempotency-Key', 'idem-outbox-001')
            ->postJson('/api/v1/merchant/payments', [
                'order_id' => $orderId,
                'payment_method' => 'UPI',
                'provider_name' => 'razorpay_sim',
            ])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($token)
            ->postJson("/api/v1/merchant/payments/{$paymentId}/transition", ['status' => 'PROCESSING'])
            ->assertOk();

        $this->withToken($token)
            ->postJson("/api/v1/merchant/payments/{$paymentId}/transition", ['status' => 'CAPTURED'])
            ->assertOk();

        $this->assertDatabaseHas('outbox_events', [
            'event_type' => 'payment.captured',
            'aggregate_type' => 'payment',
            'aggregate_id' => $paymentId,
            'status' => 'PENDING',
        ]);

        $refundId = (string) $this->withToken($token)
            ->postJson('/api/v1/merchant/refunds', [
                'payment_id' => $paymentId,
                'amount_minor' => 10000,
            ])
            ->assertCreated()
            ->json('data.id');

        $this->assertDatabaseHas('outbox_events', [
            'event_type' => 'refund.succeeded',
            'aggregate_type' => 'refund',
            'aggregate_id' => $refundId,
            'status' => 'PENDING',
        ]);
    }
}
