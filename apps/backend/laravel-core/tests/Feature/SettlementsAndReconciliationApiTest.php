<?php

namespace Tests\Feature;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettlementsAndReconciliationApiTest extends TestCase
{
    use RefreshDatabase;

    private function loginAs(string $email): string
    {
        return (string) $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'PayFlow@2026',
        ])->assertOk()->json('data.token');
    }

    public function test_settlement_batch_settles_captured_payments_once_and_prevents_double_settlement(): void
    {
        $this->seed(DatabaseSeeder::class);
        $token = $this->loginAs('merchant@acme.test');

        // Clear seeded payments and ledger rows for clean math verification.
        Payment::query()->delete();
        LedgerEntry::query()->delete();
        LedgerTransaction::query()->delete();
        LedgerAccount::query()->delete();

        $orderId = (string) $this->withToken($token)
            ->postJson('/api/v1/merchant/orders', [
                'merchant_order_id' => 'ORD-STL-001',
                'amount_minor' => 100000,
                'currency' => 'INR',
            ])
            ->assertCreated()
            ->json('data.id');

        $paymentId = (string) $this->withToken($token)
            ->withHeader('Idempotency-Key', 'idem-stl-001')
            ->postJson('/api/v1/merchant/payments', [
                'order_id' => $orderId,
                'payment_method' => 'UPI',
                'provider_name' => 'razorpay_sim',
            ])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($token)
            ->postJson("/api/v1/merchant/payments/{$paymentId}/transition", [
                'status' => 'PROCESSING',
                'provider_reference' => 'rzp_ref_stl_1',
            ])->assertOk();

        $this->withToken($token)
            ->postJson("/api/v1/merchant/payments/{$paymentId}/transition", [
                'status' => 'CAPTURED',
            ])->assertOk();

        // Merchant balance before settlement = 100,000 - 1,500 (1.5% fee) = 98,500.
        $this->withToken($token)
            ->getJson('/api/v1/merchant/ledger/balance')
            ->assertOk()
            ->assertJsonPath('data.available_balance_minor', 98500);

        // Run settlement batch.
        $batch = $this->withToken($token)
            ->postJson('/api/v1/merchant/settlements/batches')
            ->assertCreated()
            ->assertJsonPath('data.status', 'SETTLED')
            ->assertJsonPath('data.gross_amount_minor', 100000)
            ->assertJsonPath('data.fee_amount_minor', 1500)
            ->assertJsonPath('data.net_amount_minor', 98500)
            ->assertJsonPath('data.items_count', 1);

        $this->assertNotNull($batch->json('data.payout_reference'));

        // Merchant payable balance drops to 0 after payout posting.
        $this->withToken($token)
            ->getJson('/api/v1/merchant/ledger/balance')
            ->assertOk()
            ->assertJsonPath('data.available_balance_minor', 0);

        // Outbox event recorded atomically.
        $this->assertDatabaseHas('outbox_events', [
            'event_type' => 'settlement.settled',
            'aggregate_type' => 'settlement',
            'aggregate_id' => $batch->json('data.id'),
        ]);

        // Re-running settlement batch must not double-settle.
        $this->withToken($token)
            ->postJson('/api/v1/merchant/settlements/batches')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'NO_ELIGIBLE_PAYMENTS');
    }

    public function test_automated_reconciliation_detects_matches_and_discrepancies(): void
    {
        $this->seed(DatabaseSeeder::class);
        $token = $this->loginAs('merchant@acme.test');

        Payment::query()->delete();

        $createCaptured = function (string $orderRef, int $amount, string $provRef) use ($token): void {
            $orderId = (string) $this->withToken($token)
                ->postJson('/api/v1/merchant/orders', [
                    'merchant_order_id' => $orderRef,
                    'amount_minor' => $amount,
                    'currency' => 'INR',
                ])->assertCreated()->json('data.id');

            $paymentId = (string) $this->withToken($token)
                ->withHeader('Idempotency-Key', 'idem-'.$orderRef)
                ->postJson('/api/v1/merchant/payments', [
                    'order_id' => $orderId,
                    'payment_method' => 'CARD',
                    'provider_name' => 'stripe_sim',
                ])->assertCreated()->json('data.id');

            $this->withToken($token)
                ->postJson("/api/v1/merchant/payments/{$paymentId}/transition", [
                    'status' => 'PROCESSING',
                    'provider_reference' => $provRef,
                ])->assertOk();

            $this->withToken($token)
                ->postJson("/api/v1/merchant/payments/{$paymentId}/transition", [
                    'status' => 'CAPTURED',
                ])->assertOk();
        };

        $createCaptured('ORD-REC-1', 50000, 'stripe_ref_1');
        $createCaptured('ORD-REC-2', 60000, 'stripe_ref_2');
        $createCaptured('ORD-REC-3', 70000, 'stripe_ref_3');

        $response = $this->withToken($token)
            ->postJson('/api/v1/merchant/reconciliation/runs', [
                'provider_name' => 'stripe_sim',
                'records' => [
                    ['provider_reference' => 'stripe_ref_1', 'amount_minor' => 50000, 'status' => 'CAPTURED'],
                    ['provider_reference' => 'stripe_ref_2', 'amount_minor' => 59000, 'status' => 'CAPTURED'],
                    ['provider_reference' => 'stripe_ref_unknown', 'amount_minor' => 10000, 'status' => 'CAPTURED'],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'DISCREPANCIES_FOUND')
            ->assertJsonPath('data.matched_count', 1)
            ->assertJsonPath('data.mismatched_count', 1)
            ->assertJsonPath('data.missing_in_provider_count', 1)
            ->assertJsonPath('data.missing_in_payflow_count', 1);

        $types = collect($response->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('AMOUNT_MISMATCH', $types);
        $this->assertContains('MISSING_IN_PROVIDER', $types);
        $this->assertContains('MISSING_IN_PAYFLOW', $types);

        $this->withToken($token)
            ->getJson('/api/v1/merchant/reconciliation/runs')
            ->assertOk()
            ->assertJsonCount(1, 'data.items');
    }
}
