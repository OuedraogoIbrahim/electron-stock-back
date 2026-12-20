<?php

namespace Tests\Feature\Finance;

use App\Models\Entreprise;
use App\Models\Immobilisation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ImmobilisationTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = '/api/v5/entreprise/immobilisations';

    private function connecter(string $slug, array $permissions): User
    {
        $entreprise = Entreprise::create(['nom' => 'Entreprise '.$slug, 'regime_fiscal' => 'RSI']);
        $this->activerLicence($entreprise->id);
        $role = Role::create([
            'entreprise_id' => $entreprise->id, 'nom' => $slug, 'slug' => $slug, 'est_systeme' => true,
        ]);
        foreach ($permissions as $code) {
            $permission = Permission::firstOrCreate(['code' => $code], ['nom' => $code, 'module' => 'finance']);
            $role->permissions()->attach($permission);
        }
        $user = User::create([
            'entreprise_id' => $entreprise->id,
            'role_id' => $role->id,
            'nom' => $slug,
            'email' => $slug.'@example.test',
            'password' => 'test-password',
            'actif' => true,
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function fiche(array $modifications = []): array
    {
        return array_replace([
            'id_local' => 'immo-essai-1',
            'libelle' => 'Matériel de bureau',
            'compte_syscohada' => '244',
            'date_acquisition' => '2024-01-01',
            'date_mise_en_service' => '2024-01-01',
            'valeur_acquisition' => 376,
            'valeur_residuelle' => 10,
            'duree_mois' => 12,
        ], $modifications);
    }

    public function test_dotation_lineaire_sur_une_annee_bissextile_et_rejeu(): void
    {
        $user = $this->connecter('comptable', ['immobilisation.view', 'immobilisation.manage']);
        $creation = $this->postJson(self::ROUTE, $this->fiche())->assertCreated();
        $id = $creation->json('data.id');
        $this->assertStringEndsWith('-000001', $creation->json('data.numero'));
        $this->postJson(self::ROUTE, $this->fiche())->assertOk()
            ->assertJsonPath('idempotent', true)->assertJsonPath('data.id', $id);

        $route = self::ROUTE.'/'.$id.'/amortissements';
        $this->getJson($route.'?date=2023-12-31')->assertOk()->assertJsonPath('data.valeur_nette_comptable', 0);
        $this->getJson($route.'?date=2024-02-29')->assertOk()
            ->assertJsonPath('data.cumul', 60)->assertJsonPath('data.valeur_nette_comptable', 316);
        $this->postJson($route, ['periode_fin' => '2024-02-29'])->assertCreated()
            ->assertJsonPath('data.dotation', '60.00');
        $this->postJson($route, ['periode_fin' => '2024-02-29'])->assertOk();
        $this->postJson($route, ['periode_fin' => '2024-01-31'])->assertUnprocessable();
        $this->postJson($route, ['periode_fin' => '2024-12-31'])->assertCreated()
            ->assertJsonPath('data.periode_debut', '2024-03-01')
            ->assertJsonPath('data.dotation', '306.00')
            ->assertJsonPath('data.valeur_nette_comptable', '10.00');
        $this->postJson($route, ['periode_fin' => '2025-01-01'])->assertUnprocessable();
        $this->putJson(self::ROUTE.'/'.$id, $this->fiche(['duree_mois' => 24]))->assertConflict();
        $this->deleteJson(self::ROUTE.'/'.$id)->assertConflict();

        $this->assertDatabaseCount('immobilisations', 1);
        $this->assertDatabaseCount('amortissements', 2);
        $this->assertDatabaseHas('journal_activites', [
            'entreprise_id' => $user->entreprise_id, 'entite_type' => 'Amortissement', 'action' => 'create',
        ]);
    }

    public function test_un_bien_non_amortissable_peut_etre_corrige_et_annule(): void
    {
        $this->connecter('comptable', ['immobilisation.view', 'immobilisation.manage']);
        $this->postJson(self::ROUTE, $this->fiche(['compte_syscohada' => '601', 'valeur_residuelle' => 400]))
            ->assertUnprocessable()->assertJsonValidationErrors(['compte_syscohada', 'valeur_residuelle']);

        $id = $this->postJson(self::ROUTE, $this->fiche(['compte_syscohada' => '223', 'duree_mois' => 0]))
            ->assertCreated()->json('data.id');
        $this->putJson(self::ROUTE.'/'.$id, $this->fiche(['libelle' => 'Terrain', 'compte_syscohada' => '223', 'duree_mois' => 0]))
            ->assertOk()->assertJsonPath('data.libelle', 'Terrain');
        $this->getJson(self::ROUTE.'/'.$id.'/amortissements?date=2025-12-31')->assertOk()
            ->assertJsonPath('data.cumul', 0)->assertJsonPath('data.valeur_nette_comptable', 376);
        $this->deleteJson(self::ROUTE.'/'.$id)->assertOk()->assertJsonPath('data.annulee', true);
        $this->getJson(self::ROUTE.'/sync?updated_since=2024-01-01T00:00:00Z')->assertOk()
            ->assertJsonPath('data.0.annulee', true);
    }

    public function test_permissions_et_isolation_des_entreprises(): void
    {
        $this->connecter('comptable', ['immobilisation.view', 'immobilisation.manage']);
        $id = $this->postJson(self::ROUTE, $this->fiche())->assertCreated()->json('data.id');

        $this->connecter('lecture', ['immobilisation.view']);
        $this->getJson(self::ROUTE)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::ROUTE.'/'.$id.'/amortissements')->assertNotFound();
        $this->postJson(self::ROUTE, $this->fiche())->assertForbidden();

        $this->connecter('vendeur', []);
        $this->getJson(self::ROUTE)->assertForbidden();
    }

    public function test_releve_incremental_avec_verrouillage_par_dotation(): void
    {
        $this->connecter('comptable', ['immobilisation.view', 'immobilisation.manage']);
        $this->travelTo(CarbonImmutable::parse('2026-01-10 10:00:00'));
        $id = $this->postJson(self::ROUTE, $this->fiche())->assertCreated()->json('data.id');

        $this->travelTo(CarbonImmutable::parse('2026-01-10 10:00:02'));
        $this->getJson(self::ROUTE)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.amortissements_exists', false);
        $routeIncrementale = self::ROUTE.'/sync?'.http_build_query(['updated_since' => now()->toISOString()]);
        $this->getJson($routeIncrementale)->assertOk()->assertJsonCount(0, 'data');

        $this->postJson(self::ROUTE.'/'.$id.'/amortissements', ['periode_fin' => '2024-02-29'])
            ->assertCreated();
        $this->getJson($routeIncrementale)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.amortissements_exists', true);

        $this->travelTo(CarbonImmutable::parse('2026-01-10 10:00:03'));
        $this->getJson(self::ROUTE.'/sync?'.http_build_query(['updated_since' => now()->toISOString()]))
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_la_liste_est_paginee_et_le_releve_contient_toutes_les_fiches(): void
    {
        $user = $this->connecter('comptable', ['immobilisation.view']);
        for ($i = 1; $i <= 17; $i++) {
            Immobilisation::create($this->fiche([
                'entreprise_id' => $user->entreprise_id,
                'user_id' => $user->id,
                'id_local' => 'immo-'.$i,
                'numero' => 'IMM-'.$i,
                'libelle' => $i === 17 ? 'Fourgonnette' : 'Rayonnage '.$i,
                'compte_syscohada' => $i === 17 ? '245' : '244',
                'annulee' => $i === 1,
            ]));
        }

        $this->getJson(self::ROUTE.'?page=2&compte_syscohada=244')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 16)
            ->assertJsonPath('meta.current_page', 2)->assertJsonPath('statistiques.enregistrees', 16)
            ->assertJsonPath('statistiques.valeur_acquisition', 6016)
            ->assertJsonPath('comptes', ['244', '245']);
        $this->getJson(self::ROUTE.'?statut=enregistree&search=Fourgon')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.compte_syscohada', '245');
        $this->getJson(self::ROUTE.'/sync?page=2')->assertOk()->assertJsonCount(17, 'data');
    }
}
