<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class SuperAdminSeeder extends Seeder
{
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
                'password' => Hash::make('PayFlow@2026'),
                'email_verified_at' => now(),
            ],
        );

        $superAdmin->syncRoles([$superAdminRole]);
    }
}
