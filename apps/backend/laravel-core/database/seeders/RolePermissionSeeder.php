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
            'webhooks.view',
            'webhooks.manage',
            'platform.merchants.view',
            'platform.merchants.manage',
            'platform.payments.view',
            'platform.providers.view',
            'platform.webhooks.view',
            'platform.webhooks.manage',
            'platform.risk.evaluate',
            'platform.audit.view',
            'platform.kyc.view',
            'platform.kyc.manage',
            'platform.settlements.view',
            'platform.reconciliation.view',
            'platform.disputes.view',
            'platform.disputes.manage',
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
                'platform.merchants.view',
                'platform.merchants.manage',
                'platform.payments.view',
                'platform.providers.view',
                'platform.webhooks.view',
                'platform.webhooks.manage',
                'platform.risk.evaluate',
                'platform.audit.view',
                'platform.kyc.view',
                'platform.kyc.manage',
                'platform.settlements.view',
                'platform.reconciliation.view',
                'platform.disputes.view',
                'platform.disputes.manage',
            ],
            // Read-only operators: can inspect merchants, payments, providers, and
            // webhooks, but cannot change merchant status or replay events.
            'platform_viewer' => [
                'dashboard.view',
                'platform.merchants.view',
                'platform.payments.view',
                'platform.providers.view',
                'platform.webhooks.view',
                'platform.audit.view',
                'platform.kyc.view',
                'platform.settlements.view',
                'platform.reconciliation.view',
                'platform.disputes.view',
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
                'webhooks.view',
                'webhooks.manage',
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
                'webhooks.view',
                'webhooks.manage',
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
