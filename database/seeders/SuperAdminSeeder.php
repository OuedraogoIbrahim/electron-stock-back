<?php

namespace Database\Seeders;

use App\Models\SuperAdmin;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Crée (ou met à jour) le compte super administrateur de la plateforme.
 *
 * C'est le SEUL moyen de créer un superadmin : aucune route API ni interface
 * ne le permet. Les identifiants sont lus dans .env :
 *   SUPERADMIN_NOM, SUPERADMIN_EMAIL, SUPERADMIN_PASSWORD
 */
class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $nom = (string) config('licence.superadmin.nom', 'Super Administrateur');
        $email = trim((string) config('licence.superadmin.email', ''));
        $password = (string) config('licence.superadmin.password', '');

        if ($email === '') {
            throw new RuntimeException('SUPERADMIN_EMAIL est vide dans .env.');
        }

        if ($password === '') {
            throw new RuntimeException(
                'Définissez SUPERADMIN_PASSWORD dans .env avant de lancer SuperAdminSeeder.'
            );
        }

        $admin = SuperAdmin::updateOrCreate(
            ['email' => $email],
            [
                'nom' => $nom,
                'password' => $password,
                'actif' => true,
            ],
        );

        $this->command?->info("Super administrateur prêt : {$admin->email}");
    }
}
