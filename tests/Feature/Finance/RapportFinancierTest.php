<?php

namespace Tests\Feature\Finance;

use App\Models\CategorieDepense;
use App\Models\CategorieProduit;
use App\Models\Configuration;
use App\Models\Depense;
use App\Models\Entrepot;
use App\Models\Entreprise;
use App\Models\MouvementStock;
use App\Models\Permission;
use App\Models\Produit;
use App\Models\Role;
use App\Models\SessionCaisse;
use App\Models\User;
use App\Services\DepenseService;
use App\Services\InventaireService;
use App\Services\MouvementStockService;
use App\Services\RapportFinancierService;
use App\Services\VenteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Tests\TestCase;

class RapportFinancierTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $entreprise;
    private Entrepot $entrepot;
    private Produit $produit;
    private User $admin;
    private Role $roleAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entreprise = Entreprise::create([
            'nom'           => 'Boutique Finance Test',
            'ifu'           => '00112233C',
            'rccm'          => 'BF-OUA-2026-B-999',
            'regime_fiscal' => 'RSI',
            'actif'         => true,
        ]);
        $this->activerLicence($this->entreprise->id);

        Configuration::create([
            'entreprise_id'                => $this->entreprise->id,
            'autoriser_stock_negatif'      => false,
            'sessions_caisse_obligatoires' => false,
            'gestion_clients_activee'      => true,
            'methode_valorisation_stock'   => 'CMP',
            'devise_defaut'                => 'XOF',
        ]);

        $this->entrepot = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom'           => 'Principal',
            'est_principal' => true,
            'actif'         => true,
        ]);

        $cat = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom'           => 'Electronique',
            'actif'         => true,
        ]);

        $this->produit = Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id'  => $cat->id,
            'nom'           => 'Routeur 4G',
            'unite_mesure'  => 'unite',
            'prix_achat'    => 10000,
            'prix_vente'    => 15000,
            'actif'         => true,
        ]);

        $this->roleAdmin = Role::create([
            'entreprise_id' => null,
            'nom'           => 'Administrateur',
            'slug'          => 'admin',
            'est_systeme'   => true,
        ]);

        foreach (['depense.view', 'depense.manage', 'report.view'] as $code) {
            $perm = Permission::firstOrCreate(
                ['code' => $code],
                ['nom' => $code, 'module' => 'finance']
            );
            $this->roleAdmin->permissions()->syncWithoutDetaching([$perm->id]);
        }

        $this->admin = User::create([
            'entreprise_id' => $this->entreprise->id,
            'role_id'       => $this->roleAdmin->id,
            'nom'           => 'Admin',
            'prenom'        => 'Test',
            'email'         => 'finance-test@example.com',
            'password'      => bcrypt('secret'),
            'actif'         => true,
        ]);

        // Approvisionner 20 unités à 10 000 XOF (CMP = 10 000)
        app(MouvementStockService::class)->appliquer([
            'entreprise_id'       => $this->entreprise->id,
            'produit_id'          => $this->produit->id,
            'entrepot_id'         => $this->entrepot->id,
            'type'                => 'entree',
            'quantite'            => 20,
            'prix_achat_unitaire' => 10000,
            'source_type'         => 'manuel',
            'user_id'             => $this->admin->id,
        ]);
    }

    public function test_compte_resultat_integre_ca_net_cmp_charges_et_ecart_caisse(): void
    {
        $venteService = app(VenteService::class);
        $depenseService = app(DepenseService::class);
        $rapportService = app(RapportFinancierService::class);

        // 1. Vente de 10 unités à 15 000 = 150 000 XOF (Coût CMP = 100 000 -> Marge = 50 000)
        $vente = $venteService->creer([
            'entreprise_id' => $this->entreprise->id,
            'entrepot_id'   => $this->entrepot->id,
            'user_id'       => $this->admin->id,
            'lignes'        => [[
                'produit_id'    => $this->produit->id,
                'quantite'      => 10,
                'prix_unitaire' => 15000,
            ]],
            'paiements' => [[
                'mode_paiement' => 'especes',
                'montant'       => 150000,
            ]],
        ]);

        // 2. Avoir de 2 unités (30 000 XOF, coût CMP 20 000) -> CA Net = 120 000, Coût net = 80 000, Marge brute = 40 000
        $venteService->creerAvoir($vente, [[
            'produit_id'    => $this->produit->id,
            'quantite'      => 2,
            'prix_unitaire' => 15000,
        ]], $this->admin->id);

        // 3. Catégorie et dépenses :
        //    - 15 000 payée (incluse)
        //    - 5 000 brouillon (exclue)
        //    - 8 000 annulée (exclue)
        CategorieDepense::creerCategoriesParDefaut($this->entreprise->id);
        $catLoyer = CategorieDepense::where('entreprise_id', $this->entreprise->id)
            ->where('code_syscohada', '622')
            ->firstOrFail();

        $depPayee = $depenseService->creer([
            'entreprise_id'        => $this->entreprise->id,
            'date_depense'         => now()->toDateString(),
            'categorie_depense_id' => $catLoyer->id,
            'libelle'              => 'Loyer mensuel',
            'montant_ht'           => 15000,
            'mode_paiement'        => 'especes',
            'statut'               => 'payee',
            'user_id'              => $this->admin->id,
        ]);
        $this->assertStringStartsWith('DEP-' . now()->format('Ym') . '-', $depPayee->numero);

        $depenseService->creer([
            'entreprise_id'        => $this->entreprise->id,
            'date_depense'         => now()->toDateString(),
            'categorie_depense_id' => $catLoyer->id,
            'libelle'              => 'Brouillon non validé',
            'montant_ht'           => 5000,
            'mode_paiement'        => 'especes',
            'statut'               => 'brouillon',
            'user_id'              => $this->admin->id,
        ]);

        $depenseService->creer([
            'entreprise_id'        => $this->entreprise->id,
            'date_depense'         => now()->toDateString(),
            'categorie_depense_id' => $catLoyer->id,
            'libelle'              => 'Dépense annulée',
            'montant_ht'           => 8000,
            'mode_paiement'        => 'especes',
            'statut'               => 'annulee',
            'user_id'              => $this->admin->id,
        ]);

        // 4. Session caisse fermée avec un écart négatif de -1 000 XOF
        SessionCaisse::create([
            'entreprise_id'           => $this->entreprise->id,
            'entrepot_id'             => $this->entrepot->id,
            'user_id'                 => $this->admin->id,
            'statut'                  => 'fermee',
            'montant_initial'         => 10000,
            'montant_final_theorique' => 160000,
            'montant_final_compte'    => 159000,
            'ecart'                   => -1000,
            'date_ouverture'          => now()->subHours(4),
            'date_fermeture'          => now(),
        ]);

        [$debut, $fin] = $rapportService->resolveDates('mois');
        $cr = $rapportService->compteResultat($this->entreprise->id, $debut, $fin);
        $sp = $rapportService->situationPatrimoniale($this->entreprise->id);

        $this->assertEquals(150000.0, $cr['ca_brut']);
        $this->assertEquals(30000.0, $cr['avoirs']);
        $this->assertEquals(120000.0, $cr['ca_net']);
        $this->assertEquals(80000.0, $cr['cout_achats_marchandises_vendues']);
        $this->assertEquals(40000.0, $cr['marge_brute']);
        $this->assertEquals(15000.0, $cr['charges_total_ttc']);
        $this->assertEquals(-1000.0, $cr['ecarts_caisse']);
        // Résultat net = 40 000 - 15 000 - 1 000 = 24 000
        $this->assertEquals(24000.0, $cr['resultat_net_exploitation']);

        // Stock restant : 20 - 10 + 2 = 12 unités à 10 000 XOF = 120 000 XOF
        $this->assertEquals(120000.0, $sp['valeur_stock_cmp']);

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v5/entreprise/depenses?per_page=1&page=2')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 3)
            ->assertJsonPath('statistiques.total', 15000)->assertJsonPath('statistiques.payees', 15000);
        $this->getJson('/api/v5/entreprise/depenses?search='.urlencode($catLoyer->nom))->assertOk()
            ->assertJsonPath('meta.total', 3);
        $this->getJson('/api/v5/entreprise/reports/par-produit?page=1')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('produits.0.id', $this->produit->id);
        $this->getJson('/api/v5/entreprise/reports/par-client?page=2')->assertOk()
            ->assertJsonCount(0, 'details')->assertJsonPath('meta.total', 1)
            ->assertJsonPath('ca_total', 150000)->assertJsonPath('avoirs', 30000);
    }

    public function test_api_depenses_idempotence_et_exports_financiers(): void
    {
        Sanctum::actingAs($this->admin);
        CategorieDepense::creerCategoriesParDefaut($this->entreprise->id);
        $cat = CategorieDepense::where('entreprise_id', $this->entreprise->id)->firstOrFail();

        $payload = [
            'id_local'             => 'uuid-depense-offline-001',
            'date_depense'         => now()->toDateString(),
            'categorie_depense_id' => $cat->id,
            'libelle'              => 'Facture électricité SONABEL',
            'montant_ht'           => 25000,
            'mode_paiement'        => 'mobile_money',
            'statut'               => 'payee',
        ];

        $res1 = $this->postJson('/api/v5/entreprise/depenses', $payload)->assertCreated();
        $res2 = $this->postJson('/api/v5/entreprise/depenses', $payload)->assertOk();

        $this->assertTrue($res2->json('idempotent'));
        $this->assertEquals($res1->json('data.id'), $res2->json('data.id'));
        $this->assertEquals(1, Depense::where('entreprise_id', $this->entreprise->id)->count());

        $this->getJson('/api/v5/entreprise/reports/financier?periode=mois')
            ->assertOk()
            ->assertJsonPath('compte_resultat.charges_total_ttc', 25000);

        $this->get('/api/v5/entreprise/reports/financier/export-pdf?periode=mois')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->get('/api/v5/entreprise/reports/financier/export-excel?periode=mois')
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_ecarts_inventaire_valorises_dans_le_resultat_et_les_exports(): void
    {
        $this->travelTo(now()->addDay()->setTime(12, 0));
        Sanctum::actingAs($this->admin);
        Configuration::where('entreprise_id', $this->entreprise->id)
            ->update(['methode_valorisation_stock' => 'FIFO', 'tva_activee' => true]);
        $stock = app(MouvementStockService::class);
        $inventaires = app(InventaireService::class);
        $donneesStock = [
            'entreprise_id' => $this->entreprise->id, 'produit_id' => $this->produit->id,
            'entrepot_id' => $this->entrepot->id, 'user_id' => $this->admin->id,
        ];
        $stock->appliquer($donneesStock + ['type' => 'entree', 'quantite' => 5, 'prix_achat_unitaire' => 15000]);
        $inventaire = $inventaires->ouvrir($this->entreprise->id, $this->entrepot->id, null, $this->admin->id);
        $inventaires->saisirComptage($inventaire->lignes->sole(), 22, $this->admin->id);

        $date = now()->toDateString();
        $filtres = '?date_debut='.$date.'&date_fin='.$date;
        $route = '/api/v5/entreprise/reports/financier';
        $this->getJson($route.$filtres)->assertOk()->assertJsonPath('compte_resultat.pertes_inventaire', 0);
        $inventaires->valider($inventaires->terminer($inventaire), $stock);
        $stock->appliquer($donneesStock + ['type' => 'ajustement', 'quantite' => 1, 'sens' => 'negatif']);

        $reserve = Entrepot::create(['entreprise_id' => $this->entreprise->id, 'nom' => 'Réserve']);
        $stock->appliquer([
            ...$donneesStock, 'entrepot_id' => $reserve->id,
            'type' => 'entree', 'quantite' => 4, 'prix_achat_unitaire' => 1000.37,
        ]);
        $inventaireReserve = $inventaires->ouvrir($this->entreprise->id, $reserve->id, null, $this->admin->id);
        $inventaires->saisirComptage($inventaireReserve->lignes->sole(), 6, $this->admin->id);
        $inventaires->valider($inventaires->terminer($inventaireReserve), $stock);

        // Ajustement historique enregistré sans valorisation.
        MouvementStock::create($donneesStock + [
            'source_type' => 'inventaire', 'source_id' => $inventaire->id,
            'type' => 'ajustement', 'sens' => 'negatif', 'quantite' => 1,
        ]);
        $this->produit->update(['prix_achat' => 45000]);
        $categorie = CategorieDepense::create([
            'entreprise_id' => $this->entreprise->id, 'nom' => 'Loyer', 'code_syscohada' => '622',
        ]);
        app(DepenseService::class)->creer([
            'entreprise_id' => $this->entreprise->id, 'user_id' => $this->admin->id,
            'date_depense' => $date, 'categorie_depense_id' => $categorie->id, 'libelle' => 'Loyer',
            'montant_ht' => 1000, 'tva_montant' => 180, 'mode_paiement' => 'credit', 'statut' => 'validee',
        ]);

        $rapport = $this->getJson($route.$filtres)->assertOk()
            ->assertJsonPath('compte_resultat.pertes_inventaire', 30000)
            ->assertJsonPath('compte_resultat.excedents_inventaire', 2000.74)
            ->assertJsonPath('compte_resultat.nb_ecarts_inventaire_sans_cout', 1)
            ->assertJsonPath('compte_resultat.resultat_net_exploitation', -28999.26)
            ->assertJsonPath('compte_resultat.cash_flow.net_constate', 0)->json();
        $this->getJson($route.$filtres.'&entrepot_id='.$reserve->id)->assertOk()
            ->assertJsonPath('compte_resultat.pertes_inventaire', 0)
            ->assertJsonPath('compte_resultat.excedents_inventaire', 2000.74);
        $lendemain = now()->addDay()->toDateString();
        $this->getJson($route.'?date_debut='.$lendemain.'&date_fin='.$lendemain)->assertOk()
            ->assertJsonPath('compte_resultat.pertes_inventaire', 0)
            ->assertJsonPath('compte_resultat.excedents_inventaire', 0);

        $html = view('reports.financier-pdf', [
            'entreprise' => $this->entreprise, 'devise' => 'XOF', 'label' => $rapport['periode_label'],
            'dateDebut' => $date, 'dateFin' => $date, 'genereLe' => $date,
            'resultat' => $rapport['compte_resultat'], 'situation' => $rapport['situation_patrimoniale'],
        ])->render();
        $this->assertStringContainsString('Pertes d’inventaire', $html);
        $this->assertStringContainsString('-30 000 XOF', $html);
        $this->assertStringContainsString('2 000,74 XOF', $html);
        $this->assertStringContainsString('Ajustements d’inventaire sans coût enregistré (1)', $html);

        $excel = $this->get($route.'/export-excel'.$filtres)->assertOk()->streamedContent();
        $fichier = tempnam(sys_get_temp_dir(), 'rapport-financier-');
        try {
            file_put_contents($fichier, $excel);
            $lignes = collect((new Xlsx)->load($fichier)->getActiveSheet()->toArray(null, true, false))->keyBy(0);
            $this->assertEquals(-30000, $lignes['Pertes d’inventaire'][2]);
            $this->assertEquals(2000.74, $lignes['Excédents d’inventaire'][2]);
            $this->assertEquals(-1000, $lignes['Total charges d\'exploitation (-)'][2]);
        } finally {
            unlink($fichier);
        }
    }
}
