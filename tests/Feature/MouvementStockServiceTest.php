<?php

namespace Tests\Feature;

use App\Exceptions\StockNegatifNonAutoriseException;
use App\Models\CategorieProduit;
use App\Models\Configuration;
use App\Models\Entrepot;
use App\Models\Entreprise;
use App\Models\Produit;
use App\Models\Role;
use App\Models\Stock;
use App\Models\User;
use App\Services\MouvementStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MouvementStockServiceTest extends TestCase
{
    use RefreshDatabase;

    private MouvementStockService $service;
    private Entreprise $entreprise;
    private Entrepot $entrepot;
    private Produit $produit;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(MouvementStockService::class);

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
            'nom' => 'Ciment 50kg',
            'prix_achat' => 4500,
            'prix_vente' => 5500,
            'actif' => true,
        ]);
    }

    public function test_entree_stock_increments_quantity_and_creates_lot(): void
    {
        $mouvement = $this->service->appliquer([
            'entreprise_id' => $this->entreprise->id,
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'type' => 'entree',
            'quantite' => 10,
            'prix_achat_unitaire' => 4500,
            'user_id' => $this->user->id,
            'motif' => 'Réception test',
        ]);

        $this->assertDatabaseHas('stocks', [
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'quantite' => 10,
            'cout_moyen_pondere' => 4500,
        ]);

        $this->assertDatabaseHas('stock_lots', [
            'quantite_initiale' => 10,
            'quantite_restante' => 10,
            'prix_achat_unitaire' => 4500,
        ]);

        $this->assertEquals(4500, $mouvement->cout_moyen_pondere_apres);
    }

    public function test_sortie_stock_decrements_quantity_and_consumes_lots(): void
    {
        // 1ère entrée : 10 unités à 4000
        $this->service->appliquer([
            'entreprise_id' => $this->entreprise->id,
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'type' => 'entree',
            'quantite' => 10,
            'prix_achat_unitaire' => 4000,
            'user_id' => $this->user->id,
        ]);

        // Sortie de 4 unités
        $this->service->appliquer([
            'entreprise_id' => $this->entreprise->id,
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'type' => 'sortie',
            'quantite' => 4,
            'user_id' => $this->user->id,
        ]);

        $this->assertDatabaseHas('stocks', [
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'quantite' => 6,
        ]);

        $this->assertDatabaseHas('stock_lots', [
            'quantite_initiale' => 10,
            'quantite_restante' => 6,
        ]);
    }

    public function test_stock_negatif_throws_exception_when_not_allowed(): void
    {
        $this->expectException(StockNegatifNonAutoriseException::class);

        // Sortie sans entrée préalable (stock actuel = 0, delta = -5)
        $this->service->appliquer([
            'entreprise_id' => $this->entreprise->id,
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'type' => 'sortie',
            'quantite' => 5,
            'user_id' => $this->user->id,
        ]);
    }

    public function test_transfert_moves_stock_between_entrepots(): void
    {
        $entrepotDest = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Entrepôt Secondaire',
            'est_principal' => false,
            'actif' => true,
        ]);

        // Entrée initiale de 20 unités sur entrepot source
        $this->service->appliquer([
            'entreprise_id' => $this->entreprise->id,
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'type' => 'entree',
            'quantite' => 20,
            'prix_achat_unitaire' => 4500,
            'user_id' => $this->user->id,
        ]);

        // Transfert de 8 unités
        $this->service->appliquer([
            'entreprise_id' => $this->entreprise->id,
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'entrepot_destination_id' => $entrepotDest->id,
            'type' => 'transfert',
            'quantite' => 8,
            'user_id' => $this->user->id,
        ]);

        // Source a 12 unités
        $this->assertDatabaseHas('stocks', [
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'quantite' => 12,
        ]);

        // Destination a 8 unités
        $this->assertDatabaseHas('stocks', [
            'produit_id' => $this->produit->id,
            'entrepot_id' => $entrepotDest->id,
            'quantite' => 8,
        ]);
    }
}
