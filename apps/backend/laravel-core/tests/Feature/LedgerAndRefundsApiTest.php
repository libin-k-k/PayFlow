<?php

namespace Tests\Feature;

use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\Payment;
use App\Modules\Ledger\Application\Services\LedgerService;
use App\Modules\Ledger\Domain\Exceptions\UnbalancedLedgerTransactionException;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LedgerAndRefundsApiTest extends TestCase
{
    use RefreshDatabase;

    private function loginAs(string $email): string
    {
        return (string) $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'PayFlow@2026',
        ])->assertOk()->json('data.token');
    }

    public function test_unbalanced_journal_is_rejected(): void
    {
        $ledger = app(LedgerService::class);

        $this->expectException(UnbalancedLedgerTransactionException::class);
        $ledger->postJournal(
            merchantId: 'mch_test',
            referenceType: 'TEST',
            referenceId: 'ref_1',
            idempotencyKey: 'unbalanced:1',
            currency: 'INR',
            description: 'Should fail',
            lines: [
                ['account_id' => 'acc_1', 'direction' => 'DEBIT', 'amount_minor' => 1000],
                ['account_id' => 'acc_2', 'direction' => 'CREDIT', 'amount_minor' => 900],
            ],
        );
    }

    public function test_capture_posts_balanced_double_entry_journal_and_refund_reverses_balance(): void
    {
        $this->seed(DatabaseSeeder::class);
        $token = $this->loginAs('merchant@acme.test');

        // 1. Create ₹10,000 (1,000,000 paise) order & payment.
        $orderId = (string) $this->withToken($token)
            ->postJson('/api/v1/merchant/orders', [
                'merchant_order_id' => 'ORD-LEDGER-001',
                'amount_minor' => 1000000,
                'currency' => 'INR',
            ])
            ->assertCreated()
            ->json('data.id');

        $paymentId = (string) $this->withToken($token)
            ->withHeader('Idempotency-Key', 'idem-ledger-001')
            ->postJson('/api/v1/merchant/payments', [
                'order_id' => $orderId,
                'payment_method' => 'CARD',
                'provider_name' => 'stripe_sim',
            ])
            ->assertCreated()
            ->json('data.id');

        // Refunding before CAPTURED is rejected.
        $this->withToken($token)
            ->postJson('/api/v1/merchant/refunds', [
                'payment_id' => $paymentId,
                'amount_minor' => 10000,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'PAYMENT_NOT_CAPTURED');

        // 2. Transition CREATED -> PROCESSING -> CAPTURED.
        $this->withToken($token)
            ->postJson("/api/v1/merchant/payments/{$paymentId}/transition", [
                'status' => 'PROCESSING',
            ])->assertOk();

        $this->withToken($token)
            ->postJson("/api/v1/merchant/payments/{$paymentId}/transition", [
                'status' => 'CAPTURED',
            ])
            ->assertOk()
            ->assertJsonPath('data.fee_minor', 15000);

        // Verify double-entry balance: SUM(DEBIT) === SUM(CREDIT) === 1,000,000.
        $tx = LedgerTransaction::query()->where('reference_id', $paymentId)->firstOrFail();
        $debits = (int) LedgerEntry::query()->where('ledger_transaction_id', $tx->id)->where('direction', 'DEBIT')->sum('amount_minor');
        $credits = (int) LedgerEntry::query()->where('ledger_transaction_id', $tx->id)->where('direction', 'CREDIT')->sum('amount_minor');
        $this->assertSame(1000000, $debits);
        $this->assertSame($debits, $credits);

        // Seeded captured payments already posted 714,812 paise. New capture adds 985,000.
        $this->withToken($token)
            ->getJson('/api/v1/merchant/ledger/balance')
            ->assertOk()
            ->assertJsonPath('data.available_balance_minor', 1699812)
            ->assertJsonPath('data.credits_minor', 1699812)
            ->assertJsonPath('data.debits_minor', 0);

        // 3. Partial refund of 200,000 paise (₹2,000).
        $this->withToken($token)
            ->postJson('/api/v1/merchant/refunds', [
                'payment_id' => $paymentId,
                'amount_minor' => 200000,
                'reason' => 'Partial return',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'SUCCEEDED')
            ->assertJsonPath('data.amount_minor', 200000);

        // Balance drops by the 200,000 paise refund.
        $this->withToken($token)
            ->getJson('/api/v1/merchant/ledger/balance')
            ->assertOk()
            ->assertJsonPath('data.available_balance_minor', 1499812)
            ->assertJsonPath('data.debits_minor', 200000);

        // 4. Over-refund (> remaining 800,000) is rejected.
        $this->withToken($token)
            ->postJson('/api/v1/merchant/refunds', [
                'payment_id' => $paymentId,
                'amount_minor' => 800001,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'REFUND_AMOUNT_EXCEEDS_AVAILABLE');

        // Ledger entries endpoint returns immutable lines.
        $this->withToken($token)
            ->getJson('/api/v1/merchant/ledger/entries')
            ->assertOk()
            ->assertJsonCount(14, 'data.items');
    }

    public function test_seeded_captured_payments_post_ledger_journals(): void
    {
        $this->seed(DatabaseSeeder::class);
        $token = $this->loginAs('merchant@acme.test');

        $this->assertTrue(
            LedgerTransaction::query()->where('idempotency_key', 'capture:pay_01jpayflowacme0000000001')->exists(),
        );

        $this->withToken($token)
            ->getJson('/api/v1/merchant/ledger/balance')
            ->assertOk()
            ->assertJsonPath('data.available_balance_minor', 714812)
            ->assertJsonPath('data.credits_minor', 714812)
            ->assertJsonPath('data.debits_minor', 0);
    }

    public function test_cross_tenant_refund_is_blocked(): void
    {
        $this->seed(DatabaseSeeder::class);
        $acmeToken = $this->loginAs('merchant@acme.test');

        $novaPayment = Payment::query()
            ->whereHas('merchant', fn ($q) => $q->where('code', 'mch_nova_02'))
            ->firstOrFail();

        $this->withToken($acmeToken)
            ->postJson('/api/v1/merchant/refunds', [
                'payment_id' => $novaPayment->id,
                'amount_minor' => 1000,
            ])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'PAYMENT_NOT_FOUND');
    }
}
