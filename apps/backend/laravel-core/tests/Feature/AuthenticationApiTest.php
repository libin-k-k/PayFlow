<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_rejects_invalid_password(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'merchant@acme.test',
            'password' => 'WrongPassword@123',
        ])
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
    }

    public function test_login_rejects_unknown_email(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'nobody@payflow.test',
            'password' => 'PayFlow@2026',
        ])
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
    }

    public function test_login_rejects_user_without_merchant_account(): void
    {
        $this->seed(DatabaseSeeder::class);

        User::query()->create([
            'name' => 'Orphan User',
            'email' => 'orphan@payflow.test',
            'password' => Hash::make('PayFlow@2026'),
            'email_verified_at' => now(),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'orphan@payflow.test',
            'password' => 'PayFlow@2026',
        ])
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'MERCHANT_NOT_ASSIGNED');
    }

    public function test_login_rejects_suspended_merchant(): void
    {
        $this->seed(DatabaseSeeder::class);

        Merchant::query()
            ->where('code', 'mch_acme_01')
            ->update(['status' => 'SUSPENDED']);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'merchant@acme.test',
            'password' => 'PayFlow@2026',
        ])
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'MERCHANT_SUSPENDED');
    }

    public function test_protected_endpoints_reject_unauthenticated_requests(): void
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->getJson('/api/v1/merchant/profile')->assertUnauthorized();
    }

    public function test_login_sets_httponly_panel_cookie_and_cookie_auth_works(): void
    {
        $this->seed(DatabaseSeeder::class);

        $login = $this->withHeader('X-PayFlow-Panel', '1')
            ->postJson('/api/v1/auth/login', [
                'email' => 'merchant@acme.test',
                'password' => 'PayFlow@2026',
            ])
            ->assertOk();

        $login->assertCookie('payflow_access_token');
        $cookie = $login->getCookie('payflow_access_token', false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());

        $this->withCredentials()
            ->withHeader('X-PayFlow-Panel', '1')
            ->withUnencryptedCookie('payflow_access_token', (string) $login->json('data.token'))
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.email', 'merchant@acme.test');
    }

    public function test_panel_cookie_without_panel_header_is_rejected(): void
    {
        $this->seed(DatabaseSeeder::class);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'merchant@acme.test',
            'password' => 'PayFlow@2026',
        ])->assertOk();

        $this->withCredentials()
            ->withUnencryptedCookie('payflow_access_token', (string) $login->json('data.token'))
            ->getJson('/api/v1/auth/me')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_login_is_rate_limited_after_repeated_failures(): void
    {
        $this->seed(DatabaseSeeder::class);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'merchant@acme.test',
                'password' => 'WrongPassword@123',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => 'merchant@acme.test',
            'password' => 'WrongPassword@123',
        ])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');
    }
}
