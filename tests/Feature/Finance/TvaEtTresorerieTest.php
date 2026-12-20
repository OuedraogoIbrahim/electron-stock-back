<?php

namespace Tests\Feature\Finance;

use App\Models\CategorieDepense;
use App\Models\CategorieProduit;
use App\Models\CompteTresorerie;
use App\Models\Configuration;
use App\Models\Entrepot;
use App\Models\Entreprise;
use App\Models\Facture;
use App\Models\Fournisseur;
use App\Models\MouvementTresorerie;
use App\Models\Permission;
use App\Models\Produit;
use App\Models\Role;
use App\Models\User;
use App\Models\Vente;
use App\Services\DepenseService;
use App\Services\MouvementStockService;
use App\Services\ReceptionFournisseurService;
use App\Services\TresorerieService;
use App\Services\TvaService;
use App\Services\VenteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TvaEtTresorerieTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $entreprise;
    private Configuration $config;
    private Entrepot $entrepot;
    private Fournisseur $fournisseur;
    private CategorieDepense $catLoyer;
    private Produit $produitStandard;
    private Produit $produitExonere;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entreprise = Entreprise::create([
            'nom'           => 'Entreprise TVA & Trésorerie',
            'regime_fiscal' => 'RSI',
            'actif'         => true,
        ]);
        $this->activerLicence($this->entreprise->id);

        $this->config = Configuration::create([
            'entreprise_id'               => $this->entreprise->id,
            'tva_activee'                 => false,
            'taux_tva_defaut'             => 18.00,
            'autoriser_stock_negatif'     => false,
            'sessions_caisse_obligatoires'=> false,
            'methode_valorisation_stock'  => 'CMP',
        ]);

        $role = Role::create([
            'nom'         => 'Admin',
            'slug'        => 'admin',
            'est_systeme' => true,
        ]);

        foreach (['facture.view', 'facture.manage', 'tresorerie.view', 'tresorerie.manage', 'tva.view', 'tva.manage'] as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['nom' => $code, 'module' => 'finance']);
            $role->permissions()->syncWithoutDetaching([$perm->id]);
        }

        $this->user = User::create([
            'entreprise_id' => $this->entreprise->id,
            'role_id'       => $role->id,
            'nom'           => 'Test',
            'email'         => 'tva-test@example.com',
            'password'      => bcrypt('password'),
            'actif'         => true,
        ]);

        $this->entrepot = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom'           => 'Entrepôt Principal',
            'est_principal' => true,
            'actif'         => true,
        ]);

        $this->fournisseur = Fournisseur::create([
            'entreprise_id' => $this->entreprise->id,
            'nom'           => 'Fournisseur Grossiste',
            'actif'         => true,
        ]);

        CategorieDepense::creerCategoriesParDefaut($this->entreprise->id);
        $this->catLoyer = CategorieDepense::where('entreprise_id', $this->entreprise->id)
            ->where('code_syscohada', '622')
            ->firstOrFail();

        $catProd = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom'           => 'Matériel',
            'actif'         => true,
        ]);

        $this->produitStandard = Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id'  => $catProd->id,
            'nom'           => 'Produit Standard 18%',
            'prix_achat'    => 10000,
            'prix_vente'    => 15000,
            'taux_tva'      => null, // hérite du taux par défaut (18%)
            'actif'         => true,
        ]);

        $this->produitExonere = Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id'  => $catProd->id,
            'nom'           => 'Produit Exonéré 0%',
            'prix_achat'    => 5000,
            'prix_vente'    => 8000,
            'taux_tva'      => 0.00,
            'actif'         => true,
        ]);

        $stockService = app(MouvementStockService::class);
        foreach ([$this->produitStandard, $this->produitExonere] as $p) {
            $stockService->appliquer([
                'entreprise_id'       => $this->entreprise->id,
                'produit_id'          => $p->id,
                'entrepot_id'         => $this->entrepot->id,
                'type'                => 'entree',
                'quantite'            => 50,
                'prix_achat_unitaire' => $p->prix_achat,
                'user_id'             => $this->user->id,
            ]);
        }
    }

    public function test_tva_desactivee_ne_facture_pas_de_tva(): void
    {
        $vente = app(VenteService::class)->creer([
            'entreprise_id' => $this->entreprise->id,
            'entrepot_id'   => $this->entrepot->id,
            'user_id'       => $this->user->id,
            'lignes'        => [
                ['produit_id' => $this->produitStandard->id, 'quantite' => 2, 'prix_unitaire' => 15000],
            ],
            'paiements'     => [
                ['mode_paiement' => 'especes', 'montant' => 30000],
            ],
        ]);

        $this->assertEquals(30000.0, (float) $vente->total_ht);
        $this->assertEquals(0.0, (float) $vente->tva_montant);
        $this->assertEquals(30000.0, (float) $vente->total);
    }

    public function test_taux_de_reception_conserves_dans_le_detail_et_la_synchronisation(): void
    {
        $this->config->update(['tva_activee' => true]);
        Sanctum::actingAs($this->user);
        $route = '/api/v5/entreprise/receptions-fournisseur';
        $donnees = [
            'fournisseur_id' => $this->fournisseur->id, 'entrepot_id' => $this->entrepot->id, 'remise' => 1500,
            'lignes' => [
                ['produit_id' => $this->produitStandard->id, 'quantite' => 1, 'prix_achat_unitaire' => 10000],
                ['produit_id' => $this->produitExonere->id, 'quantite' => 1, 'prix_achat_unitaire' => 5000, 'taux_tva' => 5.5],
            ],
        ];
        $reception = $this->postJson($route, $donnees)->assertCreated()
            ->assertJsonPath('data.total_ht', '13500.00')
            ->assertJsonPath('data.tva_montant', '1867.50')
            ->assertJsonPath('data.montant_total', '15367.50')
            ->assertJsonPath('data.taux_tva_appliques', [5.5, 18])->json('data.id');

        $montantSaisi = $this->postJson($route, [...$donnees, 'tva_montant' => '100.25'])->assertCreated()
            ->assertJsonPath('data.tva_montant', '100.25')->assertJsonPath('data.taux_tva_appliques', null)->json('data.id');

        // Les taux explicites fournis par une réception créée hors ligne sont conservés au rejeu.
        $donnees['lignes'][0]['taux_tva'] = 18;
        $this->config->update(['taux_tva_defaut' => 20]);
        $this->postJson($route, [...$donnees, 'tva_montant' => '1867.50'])->assertCreated()
            ->assertJsonPath('data.taux_tva_appliques', [5.5, 18]);

        $this->getJson($route.'/'.$reception)->assertOk()
            ->assertJsonPath('data.taux_tva_appliques', [5.5, 18]);
        $this->getJson($route.'/'.$montantSaisi)->assertOk()
            ->assertJsonPath('data.tva_montant', '100.25')->assertJsonPath('data.taux_tva_appliques', null);
        $receptions = $this->getJson($route.'/sync')->assertOk()->json('data');
        $this->assertSame([5.5, 18], collect($receptions)->firstWhere('id', $reception)['taux_tva_appliques']);
    }

    public function test_tva_activee_calcule_collectee_deductible_declaration_et_tresorerie(): void
    {
        $this->config->update(['tva_activee' => true, 'taux_tva_defaut' => 18.00]);

        $receptionService = app(ReceptionFournisseurService::class);
        $depenseService   = app(DepenseService::class);
        $tvaService       = app(TvaService::class);
        $tresorerie       = app(TresorerieService::class);

        // 1. Vente : 2 x 10 000 HT @ 18% (taux défaut) + 1 x 8 000 HT @ 0% (exonéré)
        // Total HT = 28 000 | TVA collectée (443) = 3 600 | Total TTC = 31 600
        Sanctum::actingAs($this->user);
        $venteId = $this->postJson('/api/v5/entreprise/ventes', [
            'entrepot_id'   => $this->entrepot->id,
            'lignes'        => [
                ['produit_id' => $this->produitStandard->id, 'quantite' => 2, 'prix_unitaire' => 10000],
                ['produit_id' => $this->produitExonere->id,  'quantite' => 1, 'prix_unitaire' => 8000],
            ],
            'paiements'     => [
                ['mode_paiement' => 'especes', 'montant' => 31600],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.lignes_tva.0.taux_tva', '18.00')
            ->assertJsonPath('data.lignes_tva.0.tva_montant', '3600.00')
            ->assertJsonPath('data.lignes_tva.1.taux_tva', '0.00')->json('data.id');
        $vente = Vente::findOrFail($venteId);

        $this->assertEquals(28000.0, (float) $vente->total_ht);
        $this->assertEquals(3600.0, (float) $vente->tva_montant);
        $this->assertEquals(31600.0, (float) $vente->total);

        // 2. Facture générée depuis la vente : reprend HT, TVA et TTC exacts
        $this->postJson('/api/v5/entreprise/factures', ['vente_id' => $vente->id])
            ->assertCreated();

        $facture = Facture::where('vente_id', $vente->id)->firstOrFail();
        $this->assertEquals(28000.0, (float) $facture->total_ht);
        $this->assertEquals(3600.0, (float) $facture->tva);
        $this->assertEquals(31600.0, (float) $facture->total_ttc);

        // Pas de double-comptage trésorerie si on ajoute un PaiementFacture sur une facture liée à une vente
        $this->postJson("/api/v5/entreprise/factures/{$facture->id}/paiements", [
            'mode_paiement' => 'especes',
            'montant'       => 31600,
        ])
            ->assertCreated();

        $nbMvtVente = MouvementTresorerie::where('entreprise_id', $this->entreprise->id)
            ->where('sens', 'entree')
            ->count();
        $this->assertEquals(1, $nbMvtVente);

        // 3. Réception fournisseur : 1 x 10 000 HT @ 18% -> TVA déductible achats = 1 800, TTC = 11 800
        $reception = $receptionService->creer([
            'entreprise_id'  => $this->entreprise->id,
            'fournisseur_id' => $this->fournisseur->id,
            'entrepot_id'    => $this->entrepot->id,
            'user_id'        => $this->user->id,
            'lignes'         => [
                ['produit_id' => $this->produitStandard->id, 'quantite' => 1, 'prix_achat_unitaire' => 10000],
            ],
        ]);

        $this->assertEquals(10000.0, (float) $reception->total_ht);
        $this->assertEquals(1800.0, (float) $reception->tva_montant);
        $this->assertEquals(11800.0, (float) $reception->montant_total);

        $receptionService->enregistrerPaiement($reception, [
            'montant'       => 11800,
            'mode_paiement' => 'mobile_money',
            'date_paiement' => now()->toDateString(),
            'user_id'       => $this->user->id,
        ]);

        // 4. Dépense avec TVA : 5 000 HT + 900 TVA = 5 900 TTC payée par banque
        $depenseService->creer([
            'entreprise_id'        => $this->entreprise->id,
            'date_depense'         => now()->toDateString(),
            'categorie_depense_id' => $this->catLoyer->id,
            'libelle'              => 'Prestation avec TVA',
            'montant_ht'           => 5000,
            'tva_montant'          => 900,
            'mode_paiement'        => 'virement',
            'statut'               => 'payee',
            'user_id'              => $this->user->id,
        ]);

        // 5. Calcul & déclaration TVA (443 = 3 600, 445 = 1 800 + 900 = 2 700, 444 nette = 900)
        $declaration = $tvaService->creerDeclaration($this->entreprise->id, $this->user->id, [
            'periode_debut' => now()->startOfMonth()->toDateString(),
            'periode_fin'   => now()->endOfMonth()->toDateString(),
        ]);

        $this->assertEquals(3600.0, (float) $declaration->tva_collectee);
        $this->assertEquals(1800.0, (float) $declaration->tva_deductible_achats);
        $this->assertEquals(900.0, (float) $declaration->tva_deductible_depenses);
        $this->assertEquals(2700.0, (float) $declaration->tva_deductible_totale);
        $this->assertEquals(900.0, (float) $declaration->tva_nette_a_payer);
        $this->assertEquals(0.0, (float) $declaration->credit_tva_a_reporter);

        // 6. Payer la TVA par virement bancaire -> sortie 900 sur le compte banque
        $tvaService->payer($declaration, $this->user->id, [
            'mode_paiement' => 'virement',
            'date_paiement' => now()->toDateString(),
        ]);

        // 7. Virement interne : transférer 10 000 de la Caisse vers la Banque
        $caisse = CompteTresorerie::where('entreprise_id', $this->entreprise->id)->where('type', 'caisse')->firstOrFail();
        $banque = CompteTresorerie::where('entreprise_id', $this->entreprise->id)->where('type', 'banque')->firstOrFail();

        $tresorerie->virementInterne($this->entreprise->id, $this->user->id, [
            'compte_source_id'      => $caisse->id,
            'compte_destination_id' => $banque->id,
            'montant'               => 10000,
        ]);

        // Vérification finale des soldes :
        // Caisse : +31 600 - 10 000 = 21 600
        // Mobile Money : -11 800
        // Banque : -5 900 - 900 + 10 000 = +3 200
        // Global : 31 600 - 11 800 - 5 900 - 900 = 13 000
        $soldes = $tresorerie->soldesParEntreprise($this->entreprise->id);
        $byType = collect($soldes['comptes'])->keyBy('type');

        $this->assertEquals(21600.0, $byType['caisse']['solde_actuel']);
        $this->assertEquals(-11800.0, $byType['mobile_money']['solde_actuel']);
        $this->assertEquals(3200.0, $byType['banque']['solde_actuel']);
        $this->assertEquals(13000.0, $soldes['solde_global']);

        // 8. Vérification des endpoints API Trésorerie & TVA
        $this->getJson('/api/v5/entreprise/comptes-tresorerie')
            ->assertOk()
            ->assertJsonPath('solde_global', 13000);

        $this->getJson('/api/v5/entreprise/mouvements-tresorerie?per_page=1&page=2')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('solde_periode', 13000);

        $this->getJson('/api/v5/entreprise/declarations-tva?per_page=1&page=1')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $declaration->id);

        $this->getJson('/api/v5/entreprise/declarations-tva/calculer')
            ->assertOk()
            ->assertJsonPath('data.tva_collectee', 3600)
            ->assertJsonPath('data.tva_deductible_totale', 2700)
            ->assertJsonPath('data.tva_nette_a_payer', 900);

        // 9. Le solde initial ne peut plus être modifié une fois qu'un mouvement existe sur le compte
        $this->putJson("/api/v5/entreprise/comptes-tresorerie/{$caisse->id}", [
            'solde_initial' => 999999,
        ])->assertStatus(422);
    }
}
