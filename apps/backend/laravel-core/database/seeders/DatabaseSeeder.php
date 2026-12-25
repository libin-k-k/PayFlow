<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * Demo merchants and operators are skipped in production.
     */
    public function run(): void
    {
        $this->call([
            PassportClientSeeder::class,
            RolePermissionSeeder::class,
            SuperAdminSeeder::class,
        ]);

        if (! app()->environment('production')) {
            $this->call([
                PlatformOperatorSeeder::class,
                MerchantDemoSeeder::class,
            ]);
        }
    }
}
