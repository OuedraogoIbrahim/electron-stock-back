<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Role;
use App\Models\Entreprise;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $entreprise = Entreprise::where('email', 'contact@entreprisetest.com')->first();
        $roleAdmin = Role::where('slug', 'admin')->first();

        User::updateOrCreate(
            ['email' => 'admin@gmail.com'],
            [
                'entreprise_id' => $entreprise->id,
                'role_id' => $roleAdmin->id,
                'nom' => 'Admin',
                'prenom' => 'Test',
                'telephone' => '+22670000001',
                'password' => Hash::make('password'), // à changer, uniquement pour le dev
                'actif' => true,
            ]
        );
    }
}