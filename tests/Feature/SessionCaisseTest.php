<?php

namespace Tests\Feature;

use App\Models\CategorieProduit;
use App\Models\Configuration;
use App\Models\Entrepot;
use App\Models\Entreprise;
use App\Models\Permission;
use App\Models\Produit;
use App\Models\Role;
use App\Models\User;
use App\Models\Vente;
use App\Services\MouvementStockService;
use App\Services\VenteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SessionCaisseTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $entreprise;
    private Entrepot $entrepot;
    private Produit $produit;
    private User $user;
    private VenteService $venteService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->venteService = app(VenteService::class);

        $this->entreprise = Entreprise::create([
            'nom' => 'Entreprise Caisse',
            'actif' => true,
        ]);
        $this->activerLicence($this->entreprise->id);

        Configuration::create([
            'entreprise_id' => $this->entreprise->id,
            'autoriser_stock_negatif' => false,
            'sessions_caisse_obligatoires' => true,
            'methode_valorisation_stock' => 'CMP',
        ]);

        $role = Role::create([
            'nom' => 'Admin',
            'slug' => 'admin',
            'est_systeme' => true,
        ]);

        $permission = Permission::firstOrCreate(
            ['code' => 'caisse.manage'],
            ['nom' => 'Gérer la caisse', 'module' => 'caisse']
        );
        $role->permissions()->syncWithoutDetaching([$permission->id]);

        $this->user = User::create([
            'entreprise_id' => $this->entreprise->id,
            'role_id' => $role->id,
            'nom' => 'Admin',
            'email' => 'caisse@test.com',
            'password' => bcrypt('password'),
            'actif' => true,
        ]);

        $this->entrepot = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Entrepôt Principal',
            'est_principal' => true,
            'actif' => true,
        ]);

        $categorie = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Général',
            'actif' => true,
        ]);

        $this->produit = Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => 'Produit Caisse',
            'prix_achat' => 1000,
            'prix_vente' => 2000,
            'actif' => true,
        ]);

        app(MouvementStockService::class)->appliquer([
            'entreprise_id' => $this->entreprise->id,
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'type' => 'entree',
            'quantite' => 50,
            'prix_achat_unitaire' => 1000,
            'user_id' => $this->user->id,
        ]);

        Sanctum::actingAs($this->user);
    }

    private function ouvrirSession(float $montantInitial = 20000): int
    {
        $response = $this->postJson('/api/v5/entreprise/sessions-caisse', [
            'entrepot_id' => $this->entrepot->id,
            'montant_initial' => $montantInitial,
        ])->assertCreated();

        return (int) $response->json('data.id');
    }

    private function vendre(int $sessionId, int $quantite, array $paiements): Vente
    {
        return $this->venteService->creer([
            'entreprise_id' => $this->entreprise->id,
            'entrepot_id' => $this->entrepot->id,
            'session_caisse_id' => $sessionId,
            'user_id' => $this->user->id,
            'lignes' => [
                [
                    'produit_id' => $this->produit->id,
                    'quantite' => $quantite,
                    'prix_unitaire' => 2000,
                ],
            ],
            'paiements' => $paiements,
        ]);
    }

    public function test_session_active_expose_la_ventilation_par_mode(): void
    {
        $sessionId = $this->ouvrirSession();

        $this->vendre($sessionId, 5, [
            ['mode_paiement' => 'especes', 'montant' => 6000],
            ['mode_paiement' => 'mobile_money', 'montant' => 4000],
        ]);
        $this->vendre($sessionId, 2, [
            ['mode_paiement' => 'credit', 'montant' => 4000],
        ]);
        $this->vendre($sessionId, 4, [
            ['mode_paiement' => 'carte', 'montant' => 3000],
            ['mode_paiement' => 'virement', 'montant' => 5000],
        ]);

        $venteAnnulee = $this->vendre($sessionId, 1, [
            ['mode_paiement' => 'especes', 'montant' => 2000],
        ]);
        $venteAnnulee->update(['statut' => 'annulee']);

        $response = $this->getJson(
            '/api/v5/entreprise/sessions-caisse/active?entrepot_id=' . $this->entrepot->id
        )->assertOk();

        $this->assertEquals(6000.0, (float) $response->json('data.montant_especes'));
        $this->assertEquals(4000.0, (float) $response->json('data.montant_mobile_money'));
        $this->assertEquals(3000.0, (float) $response->json('data.montant_carte'));
        $this->assertEquals(5000.0, (float) $response->json('data.montant_virement'));
        $this->assertEquals(4000.0, (float) $response->json('data.montant_credit'));
        $this->assertEquals(18000.0, (float) $response->json('data.total_encaisse'));
    }

    public function test_fermeture_fiche_la_ventilation_et_calcule_ecart_especes(): void
    {
        $sessionId = $this->ouvrirSession(20000);

        $this->vendre($sessionId, 5, [
            ['mode_paiement' => 'especes', 'montant' => 6000],
            ['mode_paiement' => 'mobile_money', 'montant' => 4000],
        ]);
        $this->vendre($sessionId, 2, [
            ['mode_paiement' => 'credit', 'montant' => 4000],
        ]);
        $this->vendre($sessionId, 4, [
            ['mode_paiement' => 'carte', 'montant' => 3000],
            ['mode_paiement' => 'virement', 'montant' => 5000],
        ]);

        $response = $this->postJson("/api/v5/entreprise/sessions-caisse/{$sessionId}/fermer", [
            'montant_final_compte' => 25000,
        ])->assertOk();

        // Théorique espèces = 20 000 + 6 000 = 26 000 ; écart = 25 000 - 26 000 = -1 000.
        $this->assertEquals(26000.0, (float) $response->json('data.montant_final_theorique'));
        $this->assertEquals(25000.0, (float) $response->json('data.montant_final_compte'));
        $this->assertEquals(-1000.0, (float) $response->json('data.ecart'));
        $this->assertEquals(6000.0, (float) $response->json('data.montant_especes'));
        $this->assertEquals(4000.0, (float) $response->json('data.montant_mobile_money'));
        $this->assertEquals(3000.0, (float) $response->json('data.montant_carte'));
        $this->assertEquals(5000.0, (float) $response->json('data.montant_virement'));
        $this->assertEquals(4000.0, (float) $response->json('data.montant_credit'));
        $this->assertEquals(18000.0, (float) $response->json('data.total_encaisse'));
        $this->assertEquals('fermee', $response->json('data.statut'));

        $this->assertDatabaseHas('sessions_caisse', [
            'id' => $sessionId,
            'statut' => 'fermee',
            'montant_especes' => 6000,
            'montant_mobile_money' => 4000,
            'montant_carte' => 3000,
            'montant_virement' => 5000,
            'montant_credit' => 4000,
        ]);

        // La ventilation enregistrée reste figée après la clôture.
        $this->assertNotNull($response->json('data.date_fermeture'));
    }
}
