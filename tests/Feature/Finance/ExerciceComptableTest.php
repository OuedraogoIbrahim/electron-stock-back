<?php

namespace Tests\Feature\Finance;

use App\Models\CategorieDepense;
use App\Models\CategorieProduit;
use App\Models\CompteTresorerie;
use App\Models\Depense;
use App\Models\Entrepot;
use App\Models\Entreprise;
use App\Models\ExerciceComptable;
use App\Models\Facture;
use App\Models\Fournisseur;
use App\Models\Immobilisation;
use App\Models\MouvementTresorerie;
use App\Models\PaiementDetteFournisseur;
use App\Models\PaiementVente;
use App\Models\Produit;
use App\Models\ReceptionFournisseur;
use App\Models\Role;
use App\Models\User;
use App\Models\Vente;
use App\Services\MouvementStockService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ExerciceComptableTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = '/api/v5/entreprise/exercices-comptables';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    }

    private function connecter(string $email, string $role = 'comptable'): User
    {
        $entreprise = Entreprise::create(['nom' => 'Boutique '.$email, 'regime_fiscal' => 'RSI']);
        $this->activerLicence($entreprise->id);
        $user = User::create([
            'entreprise_id' => $entreprise->id,
            'role_id' => Role::whereNull('entreprise_id')->where('slug', $role)->firstOrFail()->id,
            'nom' => $role,
            'email' => $email,
            'password' => 'finance-test',
            'actif' => true,
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function donnees(array $soldes = []): array
    {
        return ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31', 'soldes' => $soldes];
    }

    private function ligne(string $compte, string $libelle, int $debit, int $credit): array
    {
        return ['compte_syscohada' => $compte, 'libelle' => $libelle, 'debit' => $debit, 'credit' => $credit];
    }

    public function test_un_brouillon_doit_etre_equilibre_avant_ouverture(): void
    {
        $comptable = $this->connecter('comptable@example.test');
        $soldes = [
            ['compte_syscohada' => '5211', 'libelle' => 'Banque', 'debit' => '700.10', 'credit' => '0'],
            ['compte_syscohada' => '311', 'libelle' => 'Marchandises', 'debit' => '300.20', 'credit' => '0'],
            ['compte_syscohada' => '129', 'libelle' => 'Report débiteur', 'debit' => '20', 'credit' => '0'],
            ['compte_syscohada' => '101', 'libelle' => 'Capital', 'debit' => '0', 'credit' => '900.30'],
            ['compte_syscohada' => '401', 'libelle' => 'Fournisseurs', 'debit' => '0', 'credit' => '120'],
        ];

        $id = $this->postJson(self::ROUTE, $this->donnees(array_slice($soldes, 0, 4)))
            ->assertCreated()->assertJsonPath('data.statut', 'brouillon')->json('data.id');
        $route = self::ROUTE.'/'.$id;
        $this->postJson($route.'/ouvrir', ['version' => 1])->assertUnprocessable()->assertJsonValidationErrors('soldes');
        $this->getJson($route)->assertOk()->assertJsonPath('data.statut', 'brouillon');

        $this->putJson($route, $this->donnees($soldes) + ['version' => 1])->assertOk()
            ->assertJsonPath('data.version', 2)->assertJsonPath('data.capital_initial', '900.30')
            ->assertJsonPath('data.report_a_nouveau', '-20.00')->assertJsonCount(5, 'data.soldes');
        $this->putJson($route, $this->donnees($soldes) + ['version' => 1])->assertConflict();
        $this->postJson($route.'/ouvrir', ['version' => 1])->assertConflict();

        $this->postJson($route.'/ouvrir', ['version' => 2])->assertOk()
            ->assertJsonPath('data.statut', 'ouvert')->assertJsonPath('data.version', 3);
        $this->postJson($route.'/ouvrir', ['version' => 2])->assertOk()->assertJsonPath('data.version', 3);
        $this->putJson($route, $this->donnees($soldes) + ['version' => 3])->assertConflict();
        $this->deleteJson($route, ['version' => 3])->assertConflict();
        $this->assertDatabaseHas('journal_activites', [
            'entreprise_id' => $comptable->entreprise_id, 'entite_type' => 'ExerciceComptable', 'entite_id' => $id, 'action' => 'ouvrir',
        ]);
    }

    public function test_le_chevauchement_est_interdit_dans_la_meme_entreprise(): void
    {
        $this->connecter('comptable@example.test');
        $id = $this->postJson(self::ROUTE, $this->donnees())->assertCreated()->json('data.id');
        $this->postJson(self::ROUTE, array_replace($this->donnees(), ['date_debut' => '2026-12-31', 'date_fin' => '2027-12-31']))
            ->assertUnprocessable()->assertJsonValidationErrors('date_debut');
        $this->postJson(self::ROUTE, array_replace($this->donnees(), ['date_debut' => '2027-01-01', 'date_fin' => '2027-12-31']))
            ->assertCreated();

        $this->connecter('autre@example.test');
        $this->getJson(self::ROUTE)->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::ROUTE.'/'.$id)->assertNotFound();
        $this->postJson(self::ROUTE, $this->donnees())->assertCreated();

        $this->connecter('vendeur@example.test', 'vendeur');
        $this->getJson(self::ROUTE)->assertForbidden();
    }

    public function test_la_saisie_valide_le_compte_et_le_sens_de_chaque_solde(): void
    {
        $this->connecter('admin@example.test', 'admin');
        $solde = ['compte_syscohada' => '521', 'libelle' => 'Banque', 'debit' => 100, 'credit' => 0];
        $this->postJson(self::ROUTE, $this->donnees([$solde, $solde]))->assertUnprocessable()
            ->assertJsonValidationErrors('soldes.1.compte_syscohada');
        $this->postJson(self::ROUTE, $this->donnees([array_replace($solde, ['credit' => 50])]))
            ->assertUnprocessable()->assertJsonValidationErrors('soldes.0.debit');
        $this->postJson(self::ROUTE, $this->donnees([array_replace($solde, ['compte_syscohada' => '601'])]))
            ->assertUnprocessable()->assertJsonValidationErrors('soldes.0.compte_syscohada');

        $id = $this->postJson(self::ROUTE, $this->donnees([$solde]))->assertCreated()->json('data.id');
        $this->deleteJson(self::ROUTE.'/'.$id, ['version' => 1])->assertOk();
        $this->assertDatabaseCount('soldes_ouverture', 0);
        $this->getJson(self::ROUTE)->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_la_cloture_fige_le_resultat_et_les_etats_exportes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10'));
        $comptable = $this->connecter('cloture@example.test');
        $id = $this->postJson(self::ROUTE, $this->donnees([
            $this->ligne('521', 'Banque', 400, 0),
            $this->ligne('311', 'Marchandises', 300, 0),
            $this->ligne('101', 'Capital', 0, 700),
        ]))->assertCreated()->json('data.id');
        $route = self::ROUTE.'/'.$id;
        $this->postJson($route.'/ouvrir', ['version' => 1])->assertOk();
        $this->get($route.'/etats/pdf')->assertConflict();

        $donnees = [
            'version' => 2,
            'dotations_automatiques' => false,
            'mouvements' => [
                $this->ligne('521', 'Banque', 500, 200),
                $this->ligne('701', 'Ventes', 0, 500),
                $this->ligne('601', 'Achats', 200, 0),
            ],
            'stocks' => [['compte_syscohada' => '311', 'montant' => 350]],
        ];
        $apercu = $this->postJson($route.'/cloture/apercu', $donnees)->assertOk()
            ->assertJsonPath('cloture_possible', true)
            ->assertJsonPath('data.stocks.0.ajustement', 50)
            ->assertJsonPath('data.resultat_net', 350)
            ->assertJsonPath('data.bilan.total_actif', 1050)
            ->assertJsonPath('data.bilan.total_passif', 1050)
            ->assertJsonPath('data.tresorerie.ecart', 300)
            ->json('data');
        $this->getJson($route)->assertOk()->assertJsonPath('data.statut', 'ouvert')->assertJsonPath('data.cloture', null);

        $compte = CompteTresorerie::create(['libelle' => 'Banque', 'type' => 'banque', 'devise' => 'XOF']);
        $vente = MouvementTresorerie::create([
            'compte_tresorerie_id' => $compte->id, 'date_mouvement' => '2026-12-01', 'sens' => 'entree',
            'montant' => 500, 'libelle' => 'Vente', 'type_operation' => 'vente', 'user_id' => $comptable->id,
        ]);
        MouvementTresorerie::create([
            'compte_tresorerie_id' => $compte->id, 'date_mouvement' => '2026-12-10', 'sens' => 'sortie',
            'montant' => 200, 'libelle' => 'Achat', 'type_operation' => 'achat', 'user_id' => $comptable->id,
        ]);
        $this->postJson($route.'/cloture', $donnees + ['empreinte' => $apercu['empreinte']])->assertConflict();
        $apercu = $this->postJson($route.'/cloture/apercu', $donnees)->assertOk()->assertJsonPath('data.tresorerie.ecart', 0)->json('data');
        $confirmation = $donnees + ['empreinte' => $apercu['empreinte']];
        $this->postJson($route.'/cloture', $confirmation)->assertOk()
            ->assertJsonPath('data.statut', 'cloture')->assertJsonPath('data.version', 3)
            ->assertJsonPath('data.resultat_net', '350.00')->assertJsonPath('data.cloture', $apercu);
        $vente->update(['montant' => 600]);
        $this->postJson($route.'/cloture', $confirmation)->assertOk()->assertJsonPath('data.version', 3);
        $this->postJson($route.'/cloture/apercu', $donnees)->assertConflict();
        $this->getJson($route)->assertOk()->assertJsonPath('data.cloture.tresorerie.entrees', 500);
        $this->getJson(self::ROUTE)->assertOk()->assertJsonPath('data.0.resultat_net', '350.00')->assertJsonMissingPath('data.0.cloture');
        $this->assertDatabaseHas('journal_activites', [
            'entreprise_id' => $comptable->entreprise_id, 'entite_type' => 'ExerciceComptable', 'entite_id' => $id, 'action' => 'cloturer',
        ]);
        $pdf = $this->get($route.'/etats/pdf')->assertOk()->assertDownload('Cloture_2026-01-01_2026-12-31.pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $excel = $this->get($route.'/etats/xlsx')->assertOk()->assertDownload('Cloture_2026-01-01_2026-12-31.xlsx');
        $this->assertStringStartsWith("PK\x03\x04", $excel->streamedContent());

        $this->connecter('autre-entreprise@example.test');
        $this->postJson($route.'/cloture/apercu', $donnees)->assertNotFound();
        $this->postJson($route.'/cloture', $confirmation)->assertNotFound();
        $this->getJson($route.'/etats/pdf')->assertNotFound();
    }

    public function test_les_exports_provisoires_reprennent_l_apercu_sans_cloturer_l_exercice(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15'));
        $this->connecter('provisoire@example.test');
        $id = $this->postJson(self::ROUTE, $this->donnees())->assertCreated()->json('data.id');
        $route = self::ROUTE.'/'.$id;
        $this->postJson($route.'/ouvrir', ['version' => 1])->assertOk();
        $donnees = [
            'version' => 2, 'dotations_automatiques' => false, 'stocks' => [],
            'mouvements' => [$this->ligne('571', 'Caisse', 60, 0), $this->ligne('701', 'Ventes', 0, 60)],
        ];
        $apercu = $this->postJson($route.'/cloture/apercu', $donnees)->assertOk()
            ->assertJsonPath('cloture_possible', false)->json('data');
        $demandeExport = $donnees + ['empreinte' => $apercu['empreinte']];
        $export = $route.'/cloture/apercu/etats/';

        $pdf = $this->postJson($export.'pdf', $demandeExport)->assertOk()
            ->assertDownload('Cloture_provisoire_2026-01-01_2026-12-31.pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $excel = $this->postJson($export.'xlsx', $demandeExport)->assertOk()
            ->assertDownload('Cloture_provisoire_2026-01-01_2026-12-31.xlsx');
        $fichier = tempnam(sys_get_temp_dir(), 'cloture-');
        try {
            file_put_contents($fichier, $excel->streamedContent());
            $classeur = (new XlsxReader)->load($fichier);
            $this->assertStringContainsString('Provisoire', $classeur->getActiveSheet()->getCell('A3')->getValue());
            $this->assertEquals(60, $classeur->getSheetByName('Compte de résultat')->getCell('C6')->getValue());
            $classeur->disconnectWorksheets();
        } finally {
            unlink($fichier);
        }

        $this->assertDatabaseHas('exercices_comptables', ['id' => $id, 'statut' => 'ouvert', 'version' => 2, 'cloture' => null]);
        $this->get($route.'/etats/pdf')->assertConflict();
        $demandeDifferente = $demandeExport;
        $demandeDifferente['mouvements'][0]['debit'] = 70;
        $demandeDifferente['mouvements'][1]['credit'] = 70;
        $this->postJson($export.'pdf', $demandeDifferente)->assertConflict();
        $this->connecter('autre-provisoire@example.test');
        $this->postJson($export.'pdf', $demandeExport)->assertNotFound();
    }

    public function test_la_proposition_de_stock_retrouve_les_quantites_et_couts_a_la_date_de_fin(): void
    {
        $user = $this->connecter('stock-final@example.test');
        $magasin = Entrepot::create(['nom' => 'Magasin']);
        $depot = Entrepot::create(['nom' => 'Dépôt']);
        $categorie = CategorieProduit::create(['nom' => 'Alimentation']);
        $riz = Produit::create(['nom' => 'Riz', 'categorie_id' => $categorie->id]);
        $huile = Produit::create(['nom' => 'Huile', 'categorie_id' => $categorie->id]);
        $service = app(MouvementStockService::class);
        $mouvement = function (string $date, array $data) use ($service, $user, $magasin, $riz): int {
            $this->travelTo(CarbonImmutable::parse($date));
            $mouvement = $service->appliquer($data + [
                'entreprise_id' => $user->entreprise_id, 'user_id' => $user->id,
                'produit_id' => $riz->id, 'entrepot_id' => $magasin->id, 'type' => 'entree',
            ]);
            DB::table('mouvements_stock')->where('id', $mouvement->id)->update(['created_at' => $date]);

            return $mouvement->id;
        };

        $mouvement('2026-12-30 08:00:00', ['quantite' => 2, 'prix_achat_unitaire' => 125, 'produit_id' => $huile->id]);
        $mouvement('2026-12-31 08:00:00', ['quantite' => 10, 'prix_achat_unitaire' => 100]);
        $mouvement('2026-12-31 23:59:59', ['quantite' => 4, 'prix_achat_unitaire' => 200, 'entrepot_id' => $depot->id]);

        $id = $this->postJson(self::ROUTE, $this->donnees())->assertCreated()->json('data.id');
        $route = self::ROUTE.'/'.$id;
        $stockFinal = $route.'/cloture/stock-final';
        $this->getJson($stockFinal)->assertConflict();
        $this->postJson($route.'/ouvrir', ['version' => 1])->assertOk();
        $this->getJson($stockFinal)->assertUnprocessable();

        $transfert = $mouvement('2027-01-01 00:00:00', [
            'type' => 'transfert', 'quantite' => 3, 'entrepot_destination_id' => $depot->id,
        ]);
        $mouvement('2027-01-02 08:00:00', ['quantite' => 5, 'prix_achat_unitaire' => 300]);

        $this->getJson($stockFinal)->assertOk()
            ->assertJsonPath('data.date', '2026-12-31')
            ->assertJsonPath('data.montant', '2050.00')
            ->assertJsonPath('data.nombre_alertes', 0);

        $this->postJson($route.'/cloture/apercu', [
            'version' => 2, 'dotations_automatiques' => false, 'mouvements' => [],
            'stocks' => [['compte_syscohada' => '311', 'montant' => '2000.00']],
        ])->assertOk()->assertJsonPath('data.stocks.0.final', 2000);

        DB::table('mouvements_stock')->where('id', $transfert)->update(['etat_stock_avant' => null]);
        $this->getJson($stockFinal)->assertOk()
            ->assertJsonPath('data.montant', null)
            ->assertJsonPath('data.nombre_alertes', 2)
            ->assertJsonPath('data.exemples.0.ligne', 'Riz · Magasin')
            ->assertJsonPath('data.exemples.0.quantite', 10)
            ->assertJsonPath('data.exemples.1.quantite', 4);

        $this->connecter('autre-stock-final@example.test');
        $this->getJson($stockFinal)->assertNotFound();
    }

    public function test_la_cloture_refuse_les_mouvements_desequilibres_et_les_stocks_manquants(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31'));
        $this->connecter('stock@example.test');
        $id = $this->postJson(self::ROUTE, $this->donnees([
            $this->ligne('311', 'Marchandises', 200, 0),
            $this->ligne('101', 'Capital', 0, 200),
        ]))->assertCreated()->json('data.id');
        $route = self::ROUTE.'/'.$id;
        $this->postJson($route.'/ouvrir', ['version' => 1])->assertOk();
        $donnees = ['version' => 2, 'dotations_automatiques' => false, 'mouvements' => [], 'stocks' => []];

        $this->postJson($route.'/cloture/apercu', array_replace($donnees, ['mouvements' => [$this->ligne('601', 'Achats', 100, 0)]]))
            ->assertUnprocessable()->assertJsonValidationErrors('mouvements');
        $this->postJson($route.'/cloture/apercu', $donnees)->assertUnprocessable()->assertJsonValidationErrors('stocks');
        $donnees['stocks'] = [['compte_syscohada' => '311', 'montant' => 0]];
        $empreinte = $this->postJson($route.'/cloture/apercu', $donnees)->assertOk()
            ->assertJsonPath('data.resultat_net', -200)->assertJsonPath('cloture_possible', false)->json('data.empreinte');
        $this->postJson($route.'/cloture', $donnees + ['empreinte' => $empreinte])->assertUnprocessable();
    }

    public function test_les_dotations_automatiques_sont_rapprochees_du_registre_sans_doublon(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10'));
        $comptable = $this->connecter('dotation@example.test');
        Immobilisation::create([
            'user_id' => $comptable->id, 'numero' => 'IMM-202601-0001', 'libelle' => 'Matériel de bureau',
            'compte_syscohada' => '244', 'date_acquisition' => '2026-01-01', 'date_mise_en_service' => '2026-01-01',
            'valeur_acquisition' => 365, 'valeur_residuelle' => 0, 'duree_mois' => 12,
        ]);
        $id = $this->postJson(self::ROUTE, $this->donnees())->assertCreated()->json('data.id');
        $route = self::ROUTE.'/'.$id;
        $this->postJson($route.'/ouvrir', ['version' => 1])->assertOk();
        $donnees = ['version' => 2, 'dotations_automatiques' => true, 'mouvements' => [], 'stocks' => []];
        $this->postJson($route.'/cloture/apercu', $donnees)->assertUnprocessable()->assertJsonValidationErrors('dotations_automatiques');
        $donnees['mouvements'] = [$this->ligne('244', 'Matériel', 365, 0), $this->ligne('101', 'Capital', 0, 365)];
        $actif = $this->postJson($route.'/cloture/apercu', $donnees)->assertOk()
            ->assertJsonPath('data.dotations.0.montant', 365)->assertJsonPath('data.resultat_net', -365)
            ->assertJsonPath('data.bilan.total_actif', 0)->assertJsonPath('data.bilan.total_passif', 0)
            ->json('data.presentation.bilan.actif');
        $materiel = collect($actif)->firstWhere('libelle', 'Matériel, mobilier et actifs biologiques');
        $this->assertSame(365, $materiel['brut']);
        $this->assertSame(365, $materiel['corrections']);
        $this->assertSame(0, $materiel['montant']);

        $donnees['mouvements'][] = $this->ligne('6813', 'Dotations', 365, 0);
        $donnees['mouvements'][] = $this->ligne('2844', 'Amortissement du matériel', 0, 365);
        $this->postJson($route.'/cloture/apercu', $donnees)->assertUnprocessable()->assertJsonValidationErrors('dotations_automatiques');
        $donnees['dotations_automatiques'] = false;
        $this->postJson($route.'/cloture/apercu', $donnees)->assertOk()->assertJsonPath('data.resultat_net', -365);
    }

    public function test_les_etats_detailles_utilisent_les_balances_figees_et_le_comparatif(): void
    {
        $this->travelTo(CarbonImmutable::parse('2028-01-10'));
        $this->connecter('comparatif@example.test');
        $id = $this->postJson(self::ROUTE, $this->donnees())->assertCreated()->json('data.id');
        $route = self::ROUTE.'/'.$id;
        $this->postJson($route.'/ouvrir', ['version' => 1])->assertOk();
        $donnees = ['version' => 2, 'dotations_automatiques' => false, 'stocks' => []];
        $avant = $donnees + ['mouvements' => [$this->ligne('521', 'Banque', 100, 0), $this->ligne('701', 'Ventes', 0, 100)]];
        $empreinte = $this->postJson($route.'/cloture/apercu', $avant)->assertOk()
            ->assertJsonPath('data.presentation.comparatif', null)->json('data.empreinte');
        $archive = $this->postJson($route.'/cloture', $avant + ['empreinte' => $empreinte])
            ->assertOk()->json('data.cloture');
        unset($archive['presentation']);
        ExerciceComptable::findOrFail($id)->update(['cloture' => $archive]);
        $this->getJson($route)->assertOk()
            ->assertJsonPath('data.cloture.presentation.compte_resultat.lignes.0.reference', 'TA')
            ->assertJsonPath('data.cloture.presentation.compte_resultat.lignes.0.montant', 100);
        $this->assertSame($archive, ExerciceComptable::findOrFail($id)->cloture);

        $suivant = $this->postJson(self::ROUTE, [
            'date_debut' => '2027-01-01',
            'date_fin' => '2027-12-31',
            'soldes' => [$this->ligne('521', 'Banque', 100, 0), $this->ligne('131', 'Résultat précédent', 0, 100)],
        ])->assertCreated()->json('data.id');
        $routeSuivante = self::ROUTE.'/'.$suivant;
        $this->postJson($routeSuivante.'/ouvrir', ['version' => 1])->assertOk();
        $donnees['mouvements'] = [
            $this->ligne('131', 'Résultat précédent', 100, 0),
            $this->ligne('121', 'Report créditeur', 0, 100),
            $this->ligne('521', 'Banque', 1000, 475),
            $this->ligne('701', 'Ventes', 0, 800),
            $this->ligne('706', 'Services', 0, 200),
            $this->ligne('601', 'Achats', 300, 0),
            $this->ligne('661', 'Rémunérations', 100, 0),
            $this->ligne('671', 'Intérêts', 20, 0),
            $this->ligne('891', 'Impôt', 50, 0),
            $this->ligne('6999', 'Compte à vérifier', 5, 0),
        ];
        $reponse = $this->postJson($routeSuivante.'/cloture/apercu', $donnees)
            ->assertOk()
            ->assertJsonPath('data.resultat_net', 525)
            ->assertJsonPath('data.presentation.comparatif.date_fin', '2026-12-31')
            ->assertJsonPath('data.presentation.compte_resultat.comptes_non_affectes.0.compte', '6999')
            ->json('data');
        $postes = collect($reponse['presentation']['compte_resultat']['lignes'])->keyBy('reference');
        foreach (['XA' => 500, 'XB' => 1000, 'XC' => 700, 'XD' => 600, 'XF' => -20, 'XI' => 530] as $ref => $montant) {
            $this->assertSame($montant, $postes[$ref]['montant'], $ref);
        }
        $this->assertSame(100, $postes['XI']['precedent']);
        foreach (['actif', 'passif'] as $cote) {
            $total = collect($reponse['presentation']['bilan'][$cote])->last();
            $this->assertSame(625, $total['montant']);
            $this->assertSame(100, $total['precedent']);
        }
        $this->postJson($routeSuivante.'/cloture', $donnees + ['empreinte' => $reponse['empreinte']])
            ->assertOk()->assertJsonPath('data.cloture.presentation', $reponse['presentation']);
    }

    public function test_odisha_propose_les_mouvements_sans_doubler_les_factures_liees(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10'));
        $user = $this->connecter('mouvements@example.test');
        $entrepot = Entrepot::create(['nom' => 'Magasin']);
        $fournisseur = Fournisseur::create(['nom' => 'Grossiste']);
        $contexte = ['entrepot_id' => $entrepot->id, 'user_id' => $user->id];
        $venteAnterieure = Vente::create($contexte + ['numero' => 'VTE-01', 'total' => 120, 'created_at' => '2025-12-15']);
        $vente = Vente::create($contexte + ['numero' => 'VTE-02', 'total' => 118, 'tva_montant' => 18, 'created_at' => '2026-02-15']);
        $avoir = Vente::create($contexte + [
            'numero' => 'AV-02', 'type' => 'avoir', 'vente_origine_id' => $vente->id,
            'total' => 11.80, 'tva_montant' => 1.80, 'created_at' => '2026-02-20',
        ]);
        PaiementVente::create([
            'vente_id' => $venteAnterieure->id, 'mode_paiement' => 'virement', 'montant' => 120,
            'user_id' => $user->id, 'created_at' => '2026-01-02',
        ]);
        PaiementVente::create([
            'vente_id' => $vente->id, 'mode_paiement' => 'especes', 'montant' => 50,
            'user_id' => $user->id, 'created_at' => '2026-02-15',
        ]);
        $caisse = CompteTresorerie::create(['libelle' => 'Caisse', 'type' => 'caisse', 'devise' => 'XOF']);
        MouvementTresorerie::create([
            'compte_tresorerie_id' => $caisse->id, 'date_mouvement' => '2026-02-20', 'sens' => 'sortie',
            'montant' => 11.80, 'libelle' => 'Remboursement', 'type_operation' => 'vente',
            'source_type' => 'avoir_vente', 'source_id' => $avoir->id, 'user_id' => $user->id,
        ]);
        $factureLiee = Facture::create([
            'numero' => 'FAC-01', 'vente_id' => $vente->id, 'statut' => 'envoyee',
            'date_emission' => '2026-02-15', 'total_ttc' => 118,
        ]);
        $factureLiee->paiements()->create(['mode_paiement' => 'especes', 'montant' => 50, 'user_id' => $user->id])
            ->forceFill(['created_at' => '2026-02-15'])->save();
        $factureAutonome = Facture::create(['numero' => 'FAC-02', 'statut' => 'envoyee', 'date_emission' => '2026-05-01', 'total_ttc' => 50]);
        $factureAutonome->paiements()->create(['mode_paiement' => 'mobile_money', 'montant' => 20, 'user_id' => $user->id])
            ->forceFill(['created_at' => '2026-05-10'])->save();
        $reception = ReceptionFournisseur::create($contexte + [
            'fournisseur_id' => $fournisseur->id, 'montant_total' => 59, 'tva_montant' => 9, 'created_at' => '2026-06-01',
        ]);
        $paiementFournisseur = PaiementDetteFournisseur::create([
            'reception_fournisseur_id' => $reception->id, 'mode_paiement' => 'virement', 'montant' => 25,
            'date_paiement' => '2026-12-31', 'created_at' => '2027-01-02', 'user_id' => $user->id,
        ]);
        $banque = CompteTresorerie::create(['libelle' => 'Banque', 'type' => 'banque', 'devise' => 'XOF']);
        MouvementTresorerie::create([
            'compte_tresorerie_id' => $banque->id, 'date_mouvement' => '2027-01-02', 'sens' => 'sortie',
            'montant' => 25, 'libelle' => 'Règlement fournisseur', 'type_operation' => 'achat',
            'source_type' => 'paiement_fournisseur', 'source_id' => $paiementFournisseur->id, 'user_id' => $user->id,
        ]);
        $categorie = CategorieDepense::create(['nom' => 'Loyer', 'code_syscohada' => '622']);
        Depense::create([
            'numero' => 'DEP-01', 'date_depense' => '2026-07-01', 'categorie_depense_id' => $categorie->id, 'fournisseur_id' => $fournisseur->id,
            'libelle' => 'Loyer', 'montant_ht' => 20, 'tva_montant' => 3.60, 'montant_ttc' => 23.60, 'mode_paiement' => 'credit',
            'statut' => 'validee', 'user_id' => $user->id,
        ]);
        $id = $this->postJson(self::ROUTE, $this->donnees([
            $this->ligne('411', 'Clients', 120, 0), $this->ligne('101', 'Capital', 0, 120),
        ]))->assertCreated()->json('data.id');
        $route = self::ROUTE.'/'.$id;
        $this->getJson($route.'/cloture/mouvements')->assertConflict();
        $this->postJson($route.'/ouvrir', ['version' => 1])->assertOk();
        $proposition = $this->getJson($route.'/cloture/mouvements')->assertOk()
            ->assertJsonCount(1, 'data.a_verifier')
            ->assertJsonPath('data.a_verifier.0.operations.0.reference', 'Facture #'.$factureLiee->id)
            ->assertJsonPath('data.a_verifier.0.operations.0.details.Montant du règlement', 50)
            ->json('data');
        $parCompte = collect($proposition['mouvements'])->keyBy('compte_syscohada');
        foreach ([
            '411' => ['179.80', '201.80'],
            '701' => ['10.00', '150.00'],
            '4431' => ['1.80', '18.00'],
            '601' => ['50.00', '0.00'],
            '4452' => ['9.00', '0.00'],
            '401' => ['25.00', '82.60'],
            '622' => ['20.00', '0.00'],
            '4454' => ['3.60', '0.00'],
            '521' => ['120.00', '25.00'],
            '551' => ['20.00', '0.00'],
            '571' => ['50.00', '11.80'],
        ] as $compte => [$debit, $credit]) {
            $this->assertSame($debit, $parCompte[$compte]['debit'], (string) $compte);
            $this->assertSame($credit, $parCompte[$compte]['credit'], (string) $compte);
        }

        $donnees = [
            'version' => 2, 'dotations_automatiques' => false, 'stocks' => [], 'mouvements' => $proposition['mouvements'],
            'empreinte_mouvements' => $proposition['empreinte'],
        ];
        $empreinte = $this->postJson($route.'/cloture/apercu', $donnees)
            ->assertOk()->assertJsonPath('data.resultat_net', 70)
            ->assertJsonPath('data.tresorerie.sorties', 36.8)
            ->assertJsonPath('data.presentation.tableau_flux.ecart', 0)->json('data.empreinte');
        $factureAutonome->update(['total_ttc' => 55]);
        $this->postJson($route.'/cloture', $donnees + ['empreinte' => $empreinte])->assertConflict();
        $this->connecter('tenant-mouvements@example.test');
        $this->getJson($route.'/cloture/mouvements')->assertNotFound();
    }

    public function test_le_tableau_des_flux_rapproche_les_investissements_avec_la_balance(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10'));
        $this->connecter('flux@example.test');
        $id = $this->postJson(self::ROUTE, $this->donnees([
            $this->ligne('521', 'Banque', 1000, 0), $this->ligne('101', 'Capital', 0, 1000),
        ]))->assertCreated()->json('data.id');
        $route = self::ROUTE.'/'.$id;
        $this->postJson($route.'/ouvrir', ['version' => 1])->assertOk();
        $donnees = [
            'version' => 2, 'dotations_automatiques' => false, 'stocks' => [],
            'mouvements' => [$this->ligne('244', 'Matériel', 200, 0), $this->ligne('521', 'Banque', 0, 200)],
        ];
        $tableau = 'data.presentation.tableau_flux.';
        $this->postJson($route.'/cloture/apercu', $donnees)->assertOk()
            ->assertJsonPath($tableau.'ecart', -200)->assertJsonPath($tableau.'renseigne', false);
        $donnees['flux_tresorerie'] = ['FG' => 200];
        $empreinte = $this->postJson($route.'/cloture/apercu', $donnees)->assertOk()
            ->assertJsonPath($tableau.'ecart', -400)->json('data.empreinte');
        $this->postJson($route.'/cloture', $donnees + ['empreinte' => $empreinte])->assertUnprocessable()->assertJsonValidationErrors('flux_tresorerie');

        $donnees['flux_tresorerie'] = ['FG' => -200];
        $apercu = $this->postJson($route.'/cloture/apercu', $donnees)->assertOk()
            ->assertJsonPath($tableau.'ecart', 0)->assertJsonPath($tableau.'renseigne', true)->json('data');
        $lignes = collect($apercu['presentation']['tableau_flux']['lignes'])->keyBy('reference');
        $this->assertSame(-200, $lignes['ZG']['montant']);
        $this->assertSame(800, $lignes['ZL']['montant']);
        $this->postJson($route.'/cloture', $donnees + ['empreinte' => $apercu['empreinte']])
            ->assertOk()->assertJsonPath('data.cloture.presentation.tableau_flux', $apercu['presentation']['tableau_flux']);
        $this->get($route.'/etats/xlsx')->assertOk()->assertDownload('Cloture_2026-01-01_2026-12-31.xlsx');
    }

    public function test_importer_une_balance_csv_et_excel_regroupe_les_comptes(): void
    {
        $this->connecter('import@example.test');
        $id = $this->postJson(self::ROUTE, $this->donnees())->assertCreated()->json('data.id');
        $route = self::ROUTE.'/'.$id;
        $this->postJson($route.'/ouvrir', ['version' => 1])->assertOk();
        $import = $route.'/cloture/importer-mouvements';
        $csv = UploadedFile::fake()->createWithContent('mouvements.csv', "Compte;Libellé;Débit;Crédit\n521;Banque;1 200,25;\n521;Banque;100;\n701;Ventes;;1 300,25\n");
        $attendu = $this->postJson($import, ['fichier' => $csv])->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.compte_syscohada', '521')
            ->assertJsonPath('data.0.debit', '1300.25')
            ->assertJsonPath('data.1.credit', '1300.25')->json('data');
        $incomplet = UploadedFile::fake()->createWithContent('incomplet.csv', "Compte,Libellé,Débit,Crédit\n521,Banque,100,\n");
        $this->postJson($import, ['fichier' => $incomplet])->assertUnprocessable()->assertJsonValidationErrors('fichier');

        $excel = UploadedFile::fake()->create('mouvements.xlsx');
        $classeur = new Spreadsheet;
        $classeur->getActiveSheet()->fromArray([
            ['Compte', 'Libellé', 'Débit', 'Crédit'],
            ['521', 'Banque', 1300.25, 0],
            ['701', 'Ventes', 0, 1300.25],
        ]);
        (new Xlsx($classeur))->save($excel->getPathname());
        $this->postJson($import, ['fichier' => $excel])->assertOk()->assertJsonPath('data', $attendu);
        $this->getJson($route)->assertOk()->assertJsonPath('data.cloture', null);
    }
}
