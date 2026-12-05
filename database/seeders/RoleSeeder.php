<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\Permission;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        // Rôles système : entreprise_id = null → visibles/utilisables par toutes les entreprises
        $roles = [
            'admin' => [
                'nom' => 'Administrateur',
                'description' => 'Accès complet à l\'application',
                'permissions' => Permission::pluck('code')->toArray(), // toutes les permissions
            ],
            'magasinier' => [
                'nom' => 'Magasinier',
                'description' => 'Gestion des entrées/sorties de stock',
                'permissions' => [
                    'stock.view', 'stock.create', 'stock.update',
                    'produit.view',
                    'inventaire.view', 'inventaire.create',
                ],
            ],
            'vendeur' => [
                'nom' => 'Vendeur',
                'description' => 'Création des ventes, consultation stock',
                'permissions' => [
                    'stock.view', 'produit.view',
                    'client.view', 'vente.create', 'vente.view', 'caisse.manage',
                ],
            ],
            'comptable' => [
                'nom' => 'Comptable',
                'description' => 'Consultation des rapports, gestion des dépenses et valorisation',
                'permissions' => [
                    'report.view', 'stock.view', 'produit.view',
                    'depense.view', 'depense.manage',
                    'tresorerie.view', 'tresorerie.manage',
                    'tva.view', 'tva.manage',
                    'immobilisation.view', 'immobilisation.manage',
                    'exercice.view', 'exercice.manage',
                ],
            ],
        ];

        foreach ($roles as $slug => $data) {
            $role = Role::updateOrCreate(
                ['entreprise_id' => null, 'slug' => $slug],
                [
                    'nom' => $data['nom'],
                    'description' => $data['description'],
                    'est_systeme' => true,
                ]
            );

            $permissionIds = Permission::whereIn('code', $data['permissions'])->pluck('id');
            $role->permissions()->sync($permissionIds);
        }
    }
}
