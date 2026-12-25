<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Merchant;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

class PlatformAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'core_test_secret_0123456789abcdef0123';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payflow.internal.laravel_secret' => self::SECRET,
            'payflow.internal.services.orchestrator' => 'http://orchestrator.test',
            'payflow.internal.services.webhook' => 'http://webhook.test',
            'payflow.internal.services.risk' => 'http://risk.test',
        ]);

        $this->seed(DatabaseSeeder::class);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function adminEndpoints(): array
    {
        $merchantId = 'mch_acme_01';

        return [
            'providers status' => ['GET', '/api/v1/admin/providers/status', []],
            'webhook dlq' => ['GET', '/api/v1/admin/webhooks/dlq', []],
            'webhook replay' => ['POST', '/api/v1/admin/webhooks/dlq/evt_dlq_001/replay', []],
            'risk evaluate' => ['POST', '/api/v1/admin/risk/evaluate', [
                'merchant_id' => $merchantId,
                'amount_minor' => 10000,
                'currency' => 'INR',
            ]],
            'merchant list' => ['GET', '/api/v1/admin/merchants', []],
            'merchant status change' => ['PATCH', "/api/v1/admin/merchants/{$merchantId}/status", [
                'status' => 'SUSPENDED',
                'reason' => 'Chargeback review',
            ]],
            'payment list' => ['GET', '/api/v1/admin/payments', []],
            'audit log list' => ['GET', '/api/v1/admin/audit-logs', []],
            'routing plan' => ['GET', '/api/v1/admin/providers/routing', []],
            'kyc list' => ['GET', '/api/v1/admin/kyc', []],
            'kyc update' => ['PATCH', "/api/v1/admin/merchants/{$merchantId}/kyc", [
                'kyc_status' => 'UNDER_REVIEW',
                'reason' => 'Documents pending',
            ]],
            'settlement list' => ['GET', '/api/v1/admin/settlements', []],
            'reconciliation list' => ['GET', '/api/v1/admin/reconciliation/runs', []],
            'dispute list' => ['GET', '/api/v1/admin/disputes', []],
            'dispute resolve' => ['POST', '/api/v1/admin/disputes/dsp_missing/resolve', [
                'status' => 'UNDER_REVIEW',
            ]],
        ];
    }

    public function test_admin_endpoints_reject_unauthenticated_requests(): void
    {
        foreach (self::adminEndpoints() as [$method, $uri, $body]) {
            $this->json($method, $uri, $body)
                ->assertUnauthorized()
                ->assertJsonPath('error.code', 'UNAUTHENTICATED');
        }
    }

    public function test_merchant_users_cannot_reach_any_admin_endpoint(): void
    {
        $merchantOwner = $this->userByEmail('merchant@acme.test');
        Passport::actingAs($merchantOwner, ['*'], 'api');

        foreach (self::adminEndpoints() as [$method, $uri, $body]) {
            $this->json($method, $uri, $body)
                ->assertForbidden()
                ->assertJsonPath('error.code', 'FORBIDDEN');
        }
    }

    public function test_viewer_can_read_but_not_change_platform_state(): void
    {
        Passport::actingAs($this->userByEmail('viewer@platform.test'), ['*'], 'api');
        Http::fake([
            'orchestrator.test/*' => Http::response(['service' => 'payment-orchestrator', 'providers' => []], 200),
            'webhook.test/*' => Http::response(['items' => []], 200),
        ]);

        $this->getJson('/api/v1/admin/merchants')->assertOk()->assertJsonPath('success', true);
        $this->getJson('/api/v1/admin/payments')->assertOk();
        $this->getJson('/api/v1/admin/audit-logs')->assertOk();
        $this->getJson('/api/v1/admin/providers/status')->assertOk();
        $this->getJson('/api/v1/admin/providers/routing')->assertOk();
        $this->getJson('/api/v1/admin/kyc')->assertOk();
        $this->getJson('/api/v1/admin/settlements')->assertOk();
        $this->getJson('/api/v1/admin/reconciliation/runs')->assertOk();
        $this->getJson('/api/v1/admin/disputes')->assertOk();
        $this->getJson('/api/v1/admin/webhooks/dlq')->assertOk();

        $this->postJson('/api/v1/admin/webhooks/dlq/evt_dlq_001/replay')->assertForbidden();
        $this->postJson('/api/v1/admin/risk/evaluate', [
            'merchant_id' => 'mch_acme_01',
            'amount_minor' => 10000,
            'currency' => 'INR',
        ])->assertForbidden();
        $this->patchJson('/api/v1/admin/merchants/mch_acme_01/status', [
            'status' => 'SUSPENDED',
            'reason' => 'Viewer should not change status',
        ])->assertForbidden();
        $this->patchJson('/api/v1/admin/merchants/mch_acme_01/kyc', [
            'kyc_status' => 'REJECTED',
            'reason' => 'Viewer should not change KYC',
        ])->assertForbidden();
        $this->postJson('/api/v1/admin/disputes/dsp_missing/resolve', [
            'status' => 'WON',
        ])->assertForbidden();

        $this->assertSame('ACTIVE', Merchant::query()->where('code', 'mch_acme_01')->value('status'));
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/v1/evaluate'));
    }

    public function test_super_admin_passes_platform_checks(): void
    {
        Passport::actingAs($this->userByEmail('superadmin@payflow.test'), ['*'], 'api');
        Http::fake(['orchestrator.test/*' => Http::response(['providers' => []], 200)]);

        $this->getJson('/api/v1/admin/merchants')->assertOk();
        $this->getJson('/api/v1/admin/providers/status')->assertOk();
    }

    public function test_system_health_reports_each_service_without_leaking_addresses(): void
    {
        Passport::actingAs($this->userByEmail('viewer@platform.test'), ['*'], 'api');

        Http::fake([
            'orchestrator.test/*' => Http::response(['service' => 'payment-orchestrator', 'status' => 'ok'], 200),
            'webhook.test/*' => Http::response(['service' => 'webhook-engine', 'status' => 'ok'], 200),
            'risk.test/*' => fn () => throw new ConnectionException('connection refused by 10.0.0.12:8083'),
        ]);

        $response = $this->getJson('/api/v1/admin/system-health')
            ->assertOk()
            ->assertJsonPath('data.services.0.service', 'laravel-core')
            ->assertJsonPath('data.services.1.status', 'ONLINE')
            ->assertJsonPath('data.services.2.status', 'ONLINE')
            ->assertJsonPath('data.services.3.service', 'risk-engine')
            ->assertJsonPath('data.services.3.status', 'OFFLINE');

        $this->assertStringNotContainsString('10.0.0.12', $response->getContent());
        $this->assertStringNotContainsString('orchestrator.test', $response->getContent());
    }

    public function test_platform_ops_can_suspend_merchant_and_change_is_audited(): void
    {
        $ops = $this->userByEmail('ops@platform.test');
        Passport::actingAs($ops, ['*'], 'api');
        $merchantId = (string) Merchant::query()->where('code', 'mch_acme_01')->value('id');

        $this->patchJson("/api/v1/admin/merchants/{$merchantId}/status", [
            'status' => 'SUSPENDED',
            'reason' => 'Chargeback review',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'SUSPENDED')
            ->assertJsonMissingPath('data.legal_name')
            ->assertJsonMissingPath('data.email');

        $this->assertSame('SUSPENDED', Merchant::query()->whereKey($merchantId)->value('status'));

        $audit = AuditLog::query()->where('action', 'merchant.status.updated')->firstOrFail();
        $this->assertSame($ops->id, $audit->actor_user_id);
        $this->assertSame('ACTIVE', $audit->metadata['from']);
        $this->assertSame('SUSPENDED', $audit->metadata['to']);
        $this->assertSame('Chargeback review', $audit->metadata['reason']);
    }

    public function test_merchant_status_change_validates_input(): void
    {
        Passport::actingAs($this->userByEmail('ops@platform.test'), ['*'], 'api');
        $auditCount = AuditLog::query()->count();

        $this->patchJson('/api/v1/admin/merchants/mch_acme_01/status', ['status' => 'CLOSED', 'reason' => 'bad'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->patchJson('/api/v1/admin/merchants/mch_acme_01/status', ['status' => 'SUSPENDED'])
            ->assertUnprocessable();

        $this->patchJson('/api/v1/admin/merchants/mch_missing/status', [
            'status' => 'SUSPENDED',
            'reason' => 'Unknown merchant',
        ])->assertNotFound();

        $this->assertSame($auditCount, AuditLog::query()->count());
    }

    public function test_merchant_list_hides_sensitive_fields_and_respects_page_size_limit(): void
    {
        Passport::actingAs($this->userByEmail('viewer@platform.test'), ['*'], 'api');

        $response = $this->getJson('/api/v1/admin/merchants?per_page=1')
            ->assertOk()
            ->assertJsonPath('data.pagination.per_page', 1)
            ->assertJsonPath('data.pagination.total', 2);

        $item = $response->json('data.items.0');
        $this->assertArrayHasKey('code', $item);
        $this->assertArrayNotHasKey('legal_name', $item);
        $this->assertArrayNotHasKey('email', $item);

        $this->getJson('/api/v1/admin/merchants?per_page=500')->assertUnprocessable();
    }

    public function test_payment_list_filters_by_status_across_merchants(): void
    {
        Passport::actingAs($this->userByEmail('viewer@platform.test'), ['*'], 'api');

        $captured = Payment::query()->where('status', 'CAPTURED')->count();

        $this->getJson('/api/v1/admin/payments?status=CAPTURED&per_page=100')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', $captured);
    }

    public function test_provider_status_is_fetched_with_signed_internal_request(): void
    {
        Passport::actingAs($this->userByEmail('viewer@platform.test'), ['*'], 'api');
        Http::fake(['orchestrator.test/*' => Http::response(['service' => 'payment-orchestrator', 'providers' => ['stripe_sim' => 'CLOSED']], 200)]);

        $this->getJson('/api/v1/admin/providers/status')
            ->assertOk()
            ->assertJsonPath('data.providers.stripe_sim', 'CLOSED');

        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'http://orchestrator.test/v1/providers/status'
            && $request->hasHeader('X-PayFlow-Service-Signature')
            && $request->header('X-PayFlow-Service-Id')[0] === 'laravel-core');
    }

    public function test_upstream_outage_returns_generic_unavailable_error(): void
    {
        Passport::actingAs($this->userByEmail('viewer@platform.test'), ['*'], 'api');
        Http::fake(fn () => throw new ConnectionException('connection refused by 10.0.0.9:8081'));

        $response = $this->getJson('/api/v1/admin/providers/status')
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'UPSTREAM_UNAVAILABLE');

        $this->assertStringNotContainsString('10.0.0.9', $response->getContent());
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    public function test_upstream_auth_mismatch_is_not_exposed_as_forbidden(): void
    {
        Passport::actingAs($this->userByEmail('viewer@platform.test'), ['*'], 'api');
        Http::fake(['orchestrator.test/*' => Http::response(['code' => 'UNAUTHORIZED'], 401)]);

        $this->getJson('/api/v1/admin/providers/status')
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'UPSTREAM_UNAVAILABLE');
    }

    public function test_replay_returns_delivery_outcome_and_is_audited(): void
    {
        Passport::actingAs($this->userByEmail('ops@platform.test'), ['*'], 'api');
        Http::fake(['webhook.test/*' => Http::response([
            'event_id' => 'evt_dlq_001',
            'status' => 'DEAD_LETTERED',
            'attempts' => 3,
            'http_status' => 503,
            'last_error' => 'merchant endpoint returned status 503',
        ], 502)]);

        $this->postJson('/api/v1/admin/webhooks/dlq/evt_dlq_001/replay')
            ->assertOk()
            ->assertJsonPath('data.status', 'DEAD_LETTERED')
            ->assertJsonPath('data.event_id', 'evt_dlq_001');

        $audit = AuditLog::query()->where('action', 'webhook.dlq.replayed')->firstOrFail();
        $this->assertSame('evt_dlq_001', $audit->resource_id);
        $this->assertSame('DEAD_LETTERED', $audit->metadata['result']);
    }

    public function test_replay_of_unknown_event_passes_through_not_found(): void
    {
        Passport::actingAs($this->userByEmail('ops@platform.test'), ['*'], 'api');
        $auditCount = AuditLog::query()->count();
        Http::fake(['webhook.test/*' => Http::response([
            'code' => 'DLQ_EVENT_NOT_FOUND',
            'message' => 'Dead-letter event was not found.',
        ], 404)]);

        $this->postJson('/api/v1/admin/webhooks/dlq/evt_missing/replay')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'DLQ_EVENT_NOT_FOUND');

        $this->assertSame($auditCount, AuditLog::query()->count());
    }

    public function test_replay_rejects_malformed_event_id_before_calling_upstream(): void
    {
        Passport::actingAs($this->userByEmail('ops@platform.test'), ['*'], 'api');
        Http::fake();

        $this->postJson('/api/v1/admin/webhooks/dlq/'.str_repeat('a', 40).'/replay')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        Http::assertNothingSent();
    }

    public function test_risk_evaluation_validates_payload_before_calling_upstream(): void
    {
        Passport::actingAs($this->userByEmail('ops@platform.test'), ['*'], 'api');
        Http::fake(['risk.test/*' => Http::response(['decision' => 'approve', 'score' => 0], 200)]);

        $this->postJson('/api/v1/admin/risk/evaluate', ['merchant_id' => 'mch_acme_01', 'amount_minor' => 0, 'currency' => 'INR'])
            ->assertUnprocessable();

        Http::assertNothingSent();

        $this->postJson('/api/v1/admin/risk/evaluate', [
            'merchant_id' => 'mch_acme_01',
            'amount_minor' => 25000,
            'currency' => 'INR',
            'ip_address' => '203.0.113.10',
        ])
            ->assertOk()
            ->assertJsonPath('data.decision', 'approve');
    }

    public function test_platform_operator_can_login_without_merchant_link(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'email' => 'ops@platform.test',
            'password' => 'PayFlow@2026',
        ])
            ->assertOk()
            ->assertJsonPath('data.user.is_super_admin', false)
            ->assertJsonPath('data.merchant', null);

        $permissions = $this->postJson('/api/v1/auth/login', [
            'email' => 'ops@platform.test',
            'password' => 'PayFlow@2026',
        ])->json('data.user.permissions');

        $this->assertContains('platform.merchants.manage', $permissions);
        $this->assertContains('platform.webhooks.manage', $permissions);
    }

    public function test_viewer_session_does_not_list_destructive_permissions(): void
    {
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'viewer@platform.test',
            'password' => 'PayFlow@2026',
        ])->assertOk();

        $permissions = $login->json('data.user.permissions');
        $this->assertContains('platform.merchants.view', $permissions);
        $this->assertNotContains('platform.merchants.manage', $permissions);
        $this->assertNotContains('platform.webhooks.manage', $permissions);
    }

    public function test_audit_log_list_returns_operator_actions_without_secrets(): void
    {
        Passport::actingAs($this->userByEmail('ops@platform.test'), ['*'], 'api');
        $merchantId = (string) Merchant::query()->where('code', 'mch_acme_01')->value('id');

        $this->patchJson("/api/v1/admin/merchants/{$merchantId}/status", [
            'status' => 'SUSPENDED',
            'reason' => 'Chargeback review',
        ])->assertOk();

        Passport::actingAs($this->userByEmail('viewer@platform.test'), ['*'], 'api');

        $response = $this->getJson('/api/v1/admin/audit-logs?per_page=10')
            ->assertOk()
            ->assertJsonPath('success', true);

        $actions = collect($response->json('data.items'))->pluck('action');
        $this->assertTrue($actions->contains('merchant.status.updated'));
        $this->assertStringNotContainsString('secret', strtolower($response->getContent()));
        $this->assertStringNotContainsString('password', strtolower($response->getContent()));
    }

    public function test_super_admin_session_lists_every_platform_permission(): void
    {
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'superadmin@payflow.test',
            'password' => 'PayFlow@2026',
        ])->assertOk();

        $this->assertContains('platform.merchants.manage', $login->json('data.user.permissions'));
        $this->assertContains('platform.webhooks.manage', $login->json('data.user.permissions'));
    }

    private function userByEmail(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }
}
