<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $guard = 'api';

        $permissions = [
            'dashboard.view',
            'payments.view',
            'payments.create',
            'payments.manage',
            'orders.view',
            'orders.create',
            'refunds.create',
            'settlements.view',
            'settlements.manage',
            'disputes.manage',
            'api_keys.view',
            'api_keys.create',
            'api_keys.revoke',
            'merchant.profile.update',
            'platform.merchants.manage',
            'platform.audit.view',
        ];

        foreach ($permissions as $permission) {
            Permission::query()->firstOrCreate([
                'name' => $permission,
                'guard_name' => $guard,
            ]);
        }

        $roleMap = [
            'platform_ops' => [
                'dashboard.view',
                'payments.view',
                'orders.view',
                'settlements.view',
                'disputes.manage',
                'platform.merchants.manage',
                'platform.audit.view',
            ],
            'merchant_owner' => [
                'dashboard.view',
                'payments.view',
                'payments.create',
                'payments.manage',
                'orders.view',
                'orders.create',
                'refunds.create',
                'settlements.view',
                'settlements.manage',
                'disputes.manage',
                'api_keys.view',
                'api_keys.create',
                'api_keys.revoke',
                'merchant.profile.update',
            ],
            'merchant_finance' => [
                'dashboard.view',
                'payments.view',
                'orders.view',
                'refunds.create',
                'settlements.view',
                'settlements.manage',
                'disputes.manage',
            ],
            'merchant_developer' => [
                'dashboard.view',
                'payments.view',
                'payments.create',
                'payments.manage',
                'orders.view',
                'orders.create',
                'api_keys.view',
                'api_keys.create',
                'api_keys.revoke',
            ],
            'merchant_viewer' => [
                'dashboard.view',
                'payments.view',
                'orders.view',
                'settlements.view',
            ],
        ];

        foreach ($roleMap as $roleName => $rolePermissions) {
            $role = Role::query()->firstOrCreate([
                'name' => $roleName,
                'guard_name' => $guard,
            ]);
            $role->syncPermissions($rolePermissions);
        }
    }
}
