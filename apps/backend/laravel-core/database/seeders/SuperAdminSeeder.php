<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class SuperAdminSeeder extends Seeder
{
    /**
     * Documented demo password. It is only used outside production.
     */
    public const DEV_PASSWORD = 'PayFlow@2026';

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Super Admin role does not need explicit permissions because
        // Gate::before in AppServiceProvider bypasses all permission checks.
        $superAdminRole = Role::query()->firstOrCreate([
            'name' => 'super_admin',
            'guard_name' => 'api',
        ]);

        $superAdmin = User::query()->updateOrCreate(
            ['email' => 'superadmin@payflow.test'],
            [
                'name' => 'PayFlow Super Admin',
                'password' => Hash::make($this->password()),
                'email_verified_at' => now(),
            ],
        );

        $superAdmin->syncRoles([$superAdminRole]);
    }

    private function password(): string
    {
        $configured = config('payflow.super_admin_password');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        if (app()->environment('production')) {
            throw new RuntimeException('PAYFLOW_SUPER_ADMIN_PASSWORD must be set before seeding production.');
        }

        return self::DEV_PASSWORD;
    }
}
