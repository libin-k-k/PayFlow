<?php

namespace Tests\Feature;

use App\Models\Dispute;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ReconciliationRun;
use App\Models\Settlement;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

class PlatformAdminOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config([
            'payflow.internal.laravel_secret' => 'core_test_secret_0123456789abcdef0123',
            'payflow.internal.services.orchestrator' => 'http://orchestrator.test',
        ]);
    }

    public function test_ops_can_update_kyc_and_change_is_audited(): void
    {
        Passport::actingAs($this->userByEmail('ops@platform.test'), ['*'], 'api');
        $merchantId = (string) Merchant::query()->where('code', 'mch_acme_01')->value('id');

        $this->patchJson("/api/v1/admin/merchants/{$merchantId}/kyc", [
            'kyc_status' => 'UNDER_REVIEW',
            'reason' => 'Waiting for GST certificate',
        ])
            ->assertOk()
            ->assertJsonPath('data.kyc_status', 'UNDER_REVIEW')
            ->assertJsonMissingPath('data.email');

        $this->assertSame('UNDER_REVIEW', Merchant::query()->whereKey($merchantId)->value('kyc_status'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'merchant.kyc.updated',
            'resource_id' => $merchantId,
        ]);
    }

    public function test_admin_lists_settlements_reconciliation_and_disputes(): void
    {
        $merchantId = (string) Merchant::query()->where('code', 'mch_acme_01')->value('id');

        Settlement::query()->create([
            'id' => 'stl_admin_01',
            'merchant_id' => $merchantId,
            'batch_reference' => 'batch_admin_01',
            'gross_amount_minor' => 10000,
            'fee_amount_minor' => 200,
            'net_amount_minor' => 9800,
            'currency' => 'INR',
            'status' => 'PENDING',
        ]);

        ReconciliationRun::query()->create([
            'id' => 'rec_admin_01',
            'merchant_id' => $merchantId,
            'provider_name' => 'razorpay_sim',
            'matched_count' => 2,
            'mismatched_count' => 1,
            'missing_in_provider_count' => 0,
            'missing_in_payflow_count' => 0,
            'discrepancies' => [],
            'status' => 'DISCREPANCIES_FOUND',
            'executed_at' => now(),
        ]);

        Order::query()->create([
            'id' => 'ord_admin_dsp_01',
            'merchant_id' => $merchantId,
            'merchant_order_id' => 'admin-dsp-01',
            'amount_minor' => 5000,
            'currency' => 'INR',
            'status' => 'PAID',
        ]);

        $payment = Payment::query()->create([
            'id' => 'pay_admin_dsp_01',
            'merchant_id' => $merchantId,
            'order_id' => 'ord_admin_dsp_01',
            'payment_reference' => 'pf_pay_admin_dsp_01',
            'amount_minor' => 5000,
            'fee_minor' => 100,
            'currency' => 'INR',
            'status' => 'CAPTURED',
            'payment_method' => 'UPI',
            'provider_name' => 'razorpay_sim',
        ]);

        Dispute::query()->create([
            'id' => 'dsp_admin_01',
            'merchant_id' => $merchantId,
            'payment_id' => $payment->id,
            'dispute_reference' => 'pf_dsp_admin_01',
            'amount_minor' => 5000,
            'currency' => 'INR',
            'reason' => 'Customer chargeback',
            'status' => 'OPEN',
        ]);

        Passport::actingAs($this->userByEmail('viewer@platform.test'), ['*'], 'api');

        $this->getJson('/api/v1/admin/settlements')
            ->assertOk()
            ->assertJsonPath('data.items.0.batch_reference', 'batch_admin_01')
            ->assertJsonPath('data.items.0.net_amount_minor', 9800);

        $this->getJson('/api/v1/admin/reconciliation/runs')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', 'rec_admin_01');

        $this->getJson('/api/v1/admin/disputes')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', 'dsp_admin_01');
    }

    public function test_ops_can_resolve_dispute(): void
    {
        $merchantId = (string) Merchant::query()->where('code', 'mch_acme_01')->value('id');
        Order::query()->create([
            'id' => 'ord_admin_dsp_02',
            'merchant_id' => $merchantId,
            'merchant_order_id' => 'admin-dsp-02',
            'amount_minor' => 2500,
            'currency' => 'INR',
            'status' => 'PAID',
        ]);
        Payment::query()->create([
            'id' => 'pay_admin_dsp_02',
            'merchant_id' => $merchantId,
            'order_id' => 'ord_admin_dsp_02',
            'payment_reference' => 'pf_pay_admin_dsp_02',
            'amount_minor' => 2500,
            'fee_minor' => 50,
            'currency' => 'INR',
            'status' => 'CAPTURED',
            'payment_method' => 'CARD',
            'provider_name' => 'stripe_sim',
        ]);
        Dispute::query()->create([
            'id' => 'dsp_admin_02',
            'merchant_id' => $merchantId,
            'payment_id' => 'pay_admin_dsp_02',
            'dispute_reference' => 'pf_dsp_admin_02',
            'amount_minor' => 2500,
            'currency' => 'INR',
            'reason' => 'Duplicate charge',
            'status' => 'OPEN',
        ]);

        Passport::actingAs($this->userByEmail('ops@platform.test'), ['*'], 'api');

        $this->postJson('/api/v1/admin/disputes/dsp_admin_02/resolve', [
            'status' => 'WON',
            'evidence_notes' => 'Provider confirmed capture',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'WON');

        $this->assertSame('WON', Dispute::query()->whereKey('dsp_admin_02')->value('status'));
    }

    public function test_routing_plan_is_proxied_from_orchestrator(): void
    {
        Http::fake([
            'orchestrator.test/*' => Http::response([
                'service' => 'payment-orchestrator',
                'routes' => [
                    ['name' => 'razorpay_sim', 'methods' => ['UPI'], 'circuit' => 'CLOSED', 'priority' => 1],
                ],
            ], 200),
        ]);

        Passport::actingAs($this->userByEmail('viewer@platform.test'), ['*'], 'api');

        $this->getJson('/api/v1/admin/providers/routing')
            ->assertOk()
            ->assertJsonPath('data.routes.0.name', 'razorpay_sim');
    }

    private function userByEmail(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }
}
