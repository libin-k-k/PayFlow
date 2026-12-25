<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Demo control panel operators for local development and tests. Production
 * never runs this seeder, so no demo operator accounts exist there.
 */
class PlatformOperatorSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $operators = [
            ['email' => 'ops@platform.test', 'name' => 'Platform Ops', 'role' => 'platform_ops'],
            ['email' => 'viewer@platform.test', 'name' => 'Platform Viewer', 'role' => 'platform_viewer'],
        ];

        foreach ($operators as $operator) {
            $user = User::query()->updateOrCreate(
                ['email' => $operator['email']],
                [
                    'name' => $operator['name'],
                    'password' => Hash::make(SuperAdminSeeder::DEV_PASSWORD),
                    'email_verified_at' => now(),
                ],
            );

            $role = Role::query()->where('name', $operator['role'])->where('guard_name', 'api')->firstOrFail();
            $user->syncRoles([$role]);
        }
    }
}
