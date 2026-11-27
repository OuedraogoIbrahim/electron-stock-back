<?php

namespace Tests\Feature;

use App\Models\CategorieProduit;
use App\Models\Client;
use App\Models\Configuration;
use App\Models\Entrepot;
use App\Models\Entreprise;
use App\Models\Produit;
use App\Models\Role;
use App\Models\User;
use App\Models\Vente;
use App\Services\MouvementStockService;
use App\Services\VenteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VenteServiceTest extends TestCase
{
    use RefreshDatabase;

    private VenteService $service;
    private Entreprise $entreprise;
    private Entrepot $entrepot;
    private Produit $produit;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(VenteService::class);

        $this->entreprise = Entreprise::create([
            'nom' => 'Entreprise Test',
            'actif' => true,
        ]);

        Configuration::create([
            'entreprise_id' => $this->entreprise->id,
            'autoriser_stock_negatif' => false,
            'sessions_caisse_obligatoires' => false,
            'gestion_clients_activee' => true,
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
            'nom' => 'Produit A',
            'prix_achat' => 1000,
            'prix_vente' => 2000,
            'actif' => true,
        ]);

        // Entrée en stock initiale de 50 unités
        app(MouvementStockService::class)->appliquer([
            'entreprise_id' => $this->entreprise->id,
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'type' => 'entree',
            'quantite' => 50,
            'prix_achat_unitaire' => 1000,
            'user_id' => $this->user->id,
        ]);
    }

    public function test_creer_vente_calculates_totals_and_deducts_stock(): void
    {
        $vente = $this->service->creer([
            'entreprise_id' => $this->entreprise->id,
            'entrepot_id' => $this->entrepot->id,
            'user_id' => $this->user->id,
            'lignes' => [
                [
                    'produit_id' => $this->produit->id,
                    'quantite' => 5,
                    'prix_unitaire' => 2000,
                ],
            ],
            'paiements' => [
                [
                    'mode_paiement' => 'especes',
                    'montant' => 10000,
                ],
            ],
        ]);

        $this->assertInstanceOf(Vente::class, $vente);
        $this->assertEquals(10000, $vente->total);
        $this->assertEquals('payee', $vente->statut_paiement);

        // Stock décrémenté de 5 (50 - 5 = 45)
        $this->assertDatabaseHas('stocks', [
            'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id,
            'quantite' => 45,
        ]);
    }

    public function test_creer_vente_respects_client_credit_limit(): void
    {
        $client = Client::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Client Douteux',
            'limite_credit' => 5000,
            'actif' => true,
        ]);

        $this->expectException(ValidationException::class);

        // Vente de 6000 impayée (dépasse la limite de crédit de 5000)
        $this->service->creer([
            'entreprise_id' => $this->entreprise->id,
            'entrepot_id' => $this->entrepot->id,
            'client_id' => $client->id,
            'user_id' => $this->user->id,
            'lignes' => [
                [
                    'produit_id' => $this->produit->id,
                    'quantite' => 3,
                    'prix_unitaire' => 2000,
                ],
            ],
            'paiements' => [],
        ]);
    }
}
