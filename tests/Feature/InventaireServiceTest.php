<?php

namespace Tests\Feature;

use App\Exceptions\InventaireDejaActifException;
use App\Models\CategorieProduit;
use App\Models\Configuration;
use App\Models\Entrepot;
use App\Models\Entreprise;
use App\Models\Inventaire;
use App\Models\Produit;
use App\Models\Role;
use App\Models\Stock;
use App\Models\User;
use App\Services\InventaireService;
use App\Services\MouvementStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventaireServiceTest extends TestCase
{
    use RefreshDatabase;

    private InventaireService $service;
    private Entreprise $entreprise;
    private Entrepot $entrepot;
    private Produit $produit;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(InventaireService::class);

        $this->entreprise = Entreprise::create([
            'nom' => 'Entreprise Test',
            'actif' => true,
        ]);

        Configuration::create([
            'entreprise_id' => $this->entreprise->id,
            'autoriser_stock_negatif' => false,
            'methode_valorisation_stock' => 'CMP',
        ]);

        $role = Role::create([
            'nom' => 'Admin',
            'slug' => 'admin',
            'est_systeme' => true,
        ]);

        $this->user = User::create([
            'entreprise_id' => $this->entreprise->id,
            'role_id' => $role->id,
            'nom' => 'Admin',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'actif' => true,
        ]);

        $this->entrepot = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Entrepôt Principal',
            'est_principal' => true,
            'actif' => true,
        ]);

        $cat = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Général',
            'actif' => true,
        ]);

        $this->produit = Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $cat->id,
            'nom' => 'Produit Inventoriable',
            'prix_achat' => 1000,
            'prix_vente' => 2000,
            'actif' => true,
        ]);

        Stock::create([
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'quantite' => 15,
            'cout_moyen_pondere' => 1000,
        ]);
    }

    public function test_ouvrir_inventaire_snapshots_stock(): void
    {
        $inventaire = $this->service->ouvrir(
            $this->entreprise->id,
            $this->entrepot->id,
            null,
            $this->user->id
        );

        $this->assertInstanceOf(Inventaire::class, $inventaire);
        $this->assertEquals('en_cours', $inventaire->statut);
        $this->assertCount(1, $inventaire->lignes);
        $this->assertEquals(15, $inventaire->lignes->first()->quantite_theorique_ouverture);
    }

    public function test_cannot_open_duplicate_active_inventaire(): void
    {
        $this->service->ouvrir(
            $this->entreprise->id,
            $this->entrepot->id,
            null,
            $this->user->id
        );

        $this->expectException(InventaireDejaActifException::class);

        $this->service->ouvrir(
            $this->entreprise->id,
            $this->entrepot->id,
            null,
            $this->user->id
        );
    }

    public function test_valider_inventaire_adjusts_stock_difference(): void
    {
        $inventaire = $this->service->ouvrir(
            $this->entreprise->id,
            $this->entrepot->id,
            null,
            $this->user->id
        );

        $ligne = $inventaire->lignes->first();
        // Comptage physique de 18 (au lieu de 15 théorique -> écart +3)
        $this->service->saisirComptage($ligne, 18, $this->user->id);

        $this->service->terminer($inventaire);
        $mouvementService = app(MouvementStockService::class);
        $valide = $this->service->valider($inventaire->fresh(), $mouvementService);

        $this->assertEquals('valide', $valide->statut);

        // Stock mis à jour à 18
        $this->assertDatabaseHas('stocks', [
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'quantite' => 18,
        ]);
    }
}
