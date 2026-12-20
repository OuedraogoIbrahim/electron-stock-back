<?php

namespace Tests\Feature;

use App\Models\Entreprise;
use App\Models\Immobilisation;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SyncExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_complet_contient_les_immobilisations_de_l_entreprise(): void
    {
        $entreprise = Entreprise::create(['nom' => 'Entreprise export']);
        $this->activerLicence($entreprise->id);
        $role = Role::create([
            'entreprise_id' => $entreprise->id,
            'nom' => 'Administrateur',
            'slug' => 'admin',
            'est_systeme' => true,
        ]);
        $user = User::create([
            'entreprise_id' => $entreprise->id,
            'role_id' => $role->id,
            'nom' => 'Admin',
            'email' => 'export@example.test',
            'password' => 'test-password',
            'actif' => true,
        ]);

        Immobilisation::create([
            'entreprise_id' => $entreprise->id,
            'user_id' => $user->id,
            'id_local' => 'immo-export-1',
            'numero' => 'IMM-000001',
            'libelle' => 'Materiel de bureau',
            'compte_syscohada' => '244',
            'date_acquisition' => '2024-01-01',
            'date_mise_en_service' => '2024-01-01',
            'valeur_acquisition' => 376,
            'valeur_residuelle' => 10,
            'duree_mois' => 12,
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v5/entreprise/export-complet')
            ->assertOk()
            ->assertJsonPath('meta.entreprise_id', $entreprise->id)
            ->assertJsonPath('data.immobilisations.0.id_local', 'immo-export-1');
    }
}
