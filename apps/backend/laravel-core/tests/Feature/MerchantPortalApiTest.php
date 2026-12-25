<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MerchantPortalApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_is_idempotent(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(2, Merchant::query()->count());
        $this->assertDatabaseHas('merchants', ['code' => 'mch_acme_01']);
        $this->assertDatabaseHas('merchants', ['code' => 'mch_nova_02']);
        $this->assertDatabaseHas('users', ['email' => 'superadmin@payflow.test']);
    }

    public function test_merchant_can_login_with_passport_token_and_logout_revokes_token(): void
    {
        $this->seed(DatabaseSeeder::class);

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'merchant@acme.test',
            'password' => 'PayFlow@2026',
        ]);

        $loginResponse
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.merchant.code', 'mch_acme_01')
            ->assertJsonPath('data.user.is_super_admin', false)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'token',
                    'token_type',
                    'user' => ['id', 'name', 'email', 'role', 'roles', 'is_super_admin'],
                    'merchant' => ['id', 'code', 'business_name'],
                ],
                'meta' => ['request_id'],
            ]);

        $token = (string) $loginResponse->json('data.token');

        // Confirm token is stored in Laravel Passport oauth_access_tokens table.
        $this->assertDatabaseCount('oauth_access_tokens', 1);

        $this->withToken($token)
            ->getJson('/api/v1/merchant/dashboard')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.currency', 'INR')
            ->assertJsonPath('data.metrics.captured_payments_count', 3)
            ->assertJsonPath('data.metrics.gross_volume_minor', 729400);

        $this->withToken($token)
            ->getJson('/api/v1/merchant/payments?status=CAPTURED')
            ->assertOk()
            ->assertJsonCount(3, 'data.items');

        $this->withToken($token)
            ->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('data.logged_out', true);

        // Clear cached guard user in this test process before re-testing the revoked Passport token.
        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_super_admin_seeder_and_gate_bypasses_all_permissions(): void
    {
        $this->seed(DatabaseSeeder::class);

        $superAdminRole = Role::query()
            ->where('name', 'super_admin')
            ->where('guard_name', 'api')
            ->firstOrFail();

        // Super Admin role has zero directly attached permissions.
        $this->assertCount(0, $superAdminRole->permissions);

        $superAdmin = User::query()->where('email', 'superadmin@payflow.test')->firstOrFail();
        $this->assertTrue($superAdmin->hasRole('super_admin', 'api'));

        // Gate::before bypasses both known Spatie permissions and any arbitrary ability.
        $this->assertTrue(Gate::forUser($superAdmin)->allows('payments.view'));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('api_keys.revoke'));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('platform.any.future.permission'));

        // Super Admin can authenticate via Passport token without needing a merchant link.
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'superadmin@payflow.test',
            'password' => 'PayFlow@2026',
        ])->assertOk()
            ->assertJsonPath('data.user.is_super_admin', true)
            ->assertJsonPath('data.merchant', null);

        $token = (string) $login->json('data.token');

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.is_super_admin', true);

        // Attach Acme merchant to verify Super Admin also bypasses route-level Spatie permission middleware.
        $acme = Merchant::query()->where('code', 'mch_acme_01')->firstOrFail();
        $acme->users()->syncWithoutDetaching([$superAdmin->id => ['role' => 'owner']]);

        $this->withToken($token)
            ->postJson('/api/v1/merchant/api-keys/key_01jpayflowacme0000000001/revoke')
            ->assertOk()
            ->assertJsonPath('data.status', 'REVOKED');
    }

    public function test_rbac_permission_middleware_blocks_viewer_from_revoking_api_keys(): void
    {
        $this->seed(DatabaseSeeder::class);

        $acme = Merchant::query()->where('code', 'mch_acme_01')->firstOrFail();
        $viewer = User::query()->create([
            'name' => 'Read Only Viewer',
            'email' => 'viewer@acme.test',
            'password' => Hash::make('PayFlow@2026'),
            'email_verified_at' => now(),
        ]);
        $acme->users()->attach($viewer->id, ['role' => 'viewer']);
        $viewer->syncRoles(['merchant_viewer']);

        $token = (string) $this->postJson('/api/v1/auth/login', [
            'email' => 'viewer@acme.test',
            'password' => 'PayFlow@2026',
        ])->assertOk()->json('data.token');

        $this->withToken($token)
            ->getJson('/api/v1/merchant/payments')
            ->assertOk();

        $this->withToken($token)
            ->postJson('/api/v1/merchant/api-keys/key_01jpayflowacme0000000001/revoke')
            ->assertForbidden();
    }

    public function test_cross_tenant_isolation_prevents_accessing_other_merchant_data(): void
    {
        $this->seed(DatabaseSeeder::class);

        $acmeToken = (string) $this->postJson('/api/v1/auth/login', [
            'email' => 'merchant@acme.test',
            'password' => 'PayFlow@2026',
        ])->json('data.token');

        $paymentsResponse = $this->withToken($acmeToken)
            ->getJson('/api/v1/merchant/payments')
            ->assertOk();

        $references = collect($paymentsResponse->json('data.items'))->pluck('payment_reference')->all();
        $this->assertNotContains('pf_pay_nova_5001', $references);

        // Acme cannot revoke Nova's API key
        $this->withToken($acmeToken)
            ->postJson('/api/v1/merchant/api-keys/key_01jpayflownova0000000001/revoke')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'API_KEY_NOT_FOUND');

        // Acme can revoke its own API key
        $this->withToken($acmeToken)
            ->postJson('/api/v1/merchant/api-keys/key_01jpayflowacme0000000001/revoke')
            ->assertOk()
            ->assertJsonPath('data.status', 'REVOKED');
    }
}
