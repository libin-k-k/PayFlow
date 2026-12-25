<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class SeederSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_password_comes_from_configuration(): void
    {
        config(['payflow.super_admin_password' => 'Custom!Passw0rd#2026']);

        $this->artisan('db:seed', ['--class' => SuperAdminSeeder::class, '--force' => true]);

        $user = User::query()->where('email', 'superadmin@payflow.test')->firstOrFail();
        $this->assertTrue(Hash::check('Custom!Passw0rd#2026', $user->password));
        $this->assertFalse(Hash::check(SuperAdminSeeder::DEV_PASSWORD, $user->password));
    }

    public function test_production_seeding_refuses_to_run_without_a_password(): void
    {
        config(['payflow.super_admin_password' => null]);
        $this->app->instance('env', 'production');

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('PAYFLOW_SUPER_ADMIN_PASSWORD must be set');
            $this->artisan('db:seed', ['--class' => SuperAdminSeeder::class, '--force' => true]);
        } finally {
            $this->app->instance('env', 'testing');
        }

        $this->assertDatabaseMissing('users', ['email' => 'superadmin@payflow.test']);
    }

    public function test_production_seeding_creates_no_demo_accounts_or_merchants(): void
    {
        config(['payflow.super_admin_password' => 'Prod!Passw0rd#2026-long']);
        $this->app->instance('env', 'production');

        try {
            $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])->assertSuccessful();
        } finally {
            $this->app->instance('env', 'testing');
        }

        $this->assertDatabaseHas('users', ['email' => 'superadmin@payflow.test']);
        $this->assertDatabaseMissing('users', ['email' => 'ops@platform.test']);
        $this->assertDatabaseMissing('users', ['email' => 'merchant@acme.test']);
        $this->assertSame(0, Merchant::query()->count());
    }
}
