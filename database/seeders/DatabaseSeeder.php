<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->call([
            PermissionSeeder::class,
            SuperAdminSeeder::class,
            // EntrepriseSeeder::class,
            RoleSeeder::class,   // dépend de PermissionSeeder
            // UserSeeder::class,   // dépend de EntrepriseSeeder + RoleSeeder
            // FournisseurSeeder::class, // Phase 6
            // DemoCompletSeeder::class,
        ]);
    }
}
