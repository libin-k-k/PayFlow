<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrdersAndPaymentsApiTest extends TestCase
{
    use RefreshDatabase;

    private function loginAs(string $email): string
    {
        return (string) $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'PayFlow@2026',
        ])->assertOk()->json('data.token');
    }

    public function test_merchant_can_create_and_fetch_order_and_rejects_duplicate_merchant_order_id(): void
    {
        $this->seed(DatabaseSeeder::class);
        $token = $this->loginAs('merchant@acme.test');

        $create = $this->withToken($token)
            ->postJson('/api/v1/merchant/orders', [
                'merchant_order_id' => 'ORD-2026-9001',
                'amount_minor' => 25050,
                'currency' => 'INR',
                'customer_email' => 'buyer@example.com',
                'description' => 'Annual subscription',
            ])
            ->assertCreated()
            ->assertJsonPath('data.merchant_order_id', 'ORD-2026-9001')
            ->assertJsonPath('data.amount_minor', 25050)
            ->assertJsonPath('data.status', 'CREATED');

        $orderId = (string) $create->json('data.id');

        $this->withToken($token)
            ->getJson("/api/v1/merchant/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.id', $orderId);

        // Duplicate merchant_order_id for same merchant returns 409.
        $this->withToken($token)
            ->postJson('/api/v1/merchant/orders', [
                'merchant_order_id' => 'ORD-2026-9001',
                'amount_minor' => 25050,
                'currency' => 'INR',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'ORDER_ALREADY_EXISTS');
    }

    public function test_payment_creation_enforces_db_backed_idempotency(): void
    {
        $this->seed(DatabaseSeeder::class);
        $token = $this->loginAs('merchant@acme.test');

        $orderId = (string) $this->withToken($token)
            ->postJson('/api/v1/merchant/orders', [
                'merchant_order_id' => 'ORD-IDEM-001',
                'amount_minor' => 100000,
                'currency' => 'INR',
            ])
            ->assertCreated()
            ->json('data.id');

        // Missing Idempotency-Key header is rejected.
        $this->withToken($token)
            ->postJson('/api/v1/merchant/payments', [
                'order_id' => $orderId,
                'payment_method' => 'UPI',
                'provider_name' => 'razorpay_sim',
            ])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REQUIRED');

        $payload = [
            'order_id' => $orderId,
            'payment_method' => 'UPI',
            'provider_name' => 'razorpay_sim',
        ];

        $initial = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'idem-pay-001')
            ->postJson('/api/v1/merchant/payments', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'CREATED')
            ->assertJsonPath('data.amount_minor', 100000);

        $paymentId = (string) $initial->json('data.id');
        $countAfterFirst = Payment::query()->count();

        // Identical replay returns original payment and does not create a duplicate.
        $replay = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'idem-pay-001')
            ->postJson('/api/v1/merchant/payments', $payload)
            ->assertCreated()
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $paymentId);

        $this->assertSame($initial->json('data.payment_reference'), $replay->json('data.payment_reference'));
        $this->assertSame($countAfterFirst, Payment::query()->count());

        // Same Idempotency-Key with different payload returns 409 conflict.
        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'idem-pay-001')
            ->postJson('/api/v1/merchant/payments', [
                'order_id' => $orderId,
                'payment_method' => 'CARD',
                'provider_name' => 'razorpay_sim',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
    }

    public function test_payment_state_machine_transitions_and_timeout_recovery(): void
    {
        $this->seed(DatabaseSeeder::class);
        $token = $this->loginAs('merchant@acme.test');

        $orderId = (string) $this->withToken($token)
            ->postJson('/api/v1/merchant/orders', [
                'merchant_order_id' => 'ORD-SM-001',
                'amount_minor' => 50000,
                'currency' => 'INR',
            ])
            ->assertCreated()
            ->json('data.id');

        $paymentId = (string) $this->withToken($token)
            ->withHeader('Idempotency-Key', 'idem-sm-001')
            ->postJson('/api/v1/merchant/payments', [
                'order_id' => $orderId,
                'payment_method' => 'CARD',
                'provider_name' => 'stripe_sim',
            ])
            ->assertCreated()
            ->json('data.id');

        // Illegal skip CREATED -> CAPTURED is rejected.
        $this->withToken($token)
            ->postJson("/api/v1/merchant/payments/{$paymentId}/transition", [
                'status' => 'CAPTURED',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_PAYMENT_TRANSITION');

        // Valid timeout recovery path: CREATED -> PROCESSING -> UNKNOWN -> CAPTURED.
        $this->withToken($token)
            ->postJson("/api/v1/merchant/payments/{$paymentId}/transition", [
                'status' => 'PROCESSING',
                'provider_reference' => 'prov_ref_1001',
                'reason' => 'Dispatched to provider',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'PROCESSING');

        $this->withToken($token)
            ->postJson("/api/v1/merchant/payments/{$paymentId}/transition", [
                'status' => 'UNKNOWN',
                'reason' => 'Provider request timed out',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'UNKNOWN');

        $captured = $this->withToken($token)
            ->postJson("/api/v1/merchant/payments/{$paymentId}/transition", [
                'status' => 'CAPTURED',
                'reason' => 'Recovered via status inquiry',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'CAPTURED');

        $this->assertNotNull($captured->json('data.captured_at'));

        // Terminal state CAPTURED -> FAILED is rejected.
        $this->withToken($token)
            ->postJson("/api/v1/merchant/payments/{$paymentId}/transition", [
                'status' => 'FAILED',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INVALID_PAYMENT_TRANSITION');

        // History records all 4 states.
        $this->withToken($token)
            ->getJson("/api/v1/merchant/payments/{$paymentId}")
            ->assertOk()
            ->assertJsonCount(4, 'data.status_history');
    }

    public function test_cross_tenant_isolation_for_orders_and_payments(): void
    {
        $this->seed(DatabaseSeeder::class);
        $acmeToken = $this->loginAs('merchant@acme.test');

        $novaOrder = Order::query()
            ->whereHas('merchant', fn ($q) => $q->where('code', 'mch_nova_02'))
            ->firstOrFail();

        $novaPayment = Payment::query()
            ->whereHas('merchant', fn ($q) => $q->where('code', 'mch_nova_02'))
            ->firstOrFail();

        // Acme cannot view Nova's order or create a payment against it.
        $this->withToken($acmeToken)
            ->getJson("/api/v1/merchant/orders/{$novaOrder->id}")
            ->assertNotFound();

        $this->withToken($acmeToken)
            ->withHeader('Idempotency-Key', 'idem-cross-tenant-1')
            ->postJson('/api/v1/merchant/payments', [
                'order_id' => $novaOrder->id,
                'payment_method' => 'UPI',
                'provider_name' => 'razorpay_sim',
            ])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'ORDER_NOT_FOUND');

        // Acme cannot view or transition Nova's payment.
        $this->withToken($acmeToken)
            ->getJson("/api/v1/merchant/payments/{$novaPayment->id}")
            ->assertNotFound();

        $this->withToken($acmeToken)
            ->postJson("/api/v1/merchant/payments/{$novaPayment->id}/transition", [
                'status' => 'CANCELLED',
            ])
            ->assertNotFound();
    }
}
