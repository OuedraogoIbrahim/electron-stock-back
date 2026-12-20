<?php

namespace Tests\Feature\Finance;

use App\Models\CategorieProduit;
use App\Models\CompteTresorerie;
use App\Models\Configuration;
use App\Models\DocumentJustificatif;
use App\Models\Entrepot;
use App\Models\Entreprise;
use App\Models\ExerciceComptable;
use App\Models\Fournisseur;
use App\Models\Permission;
use App\Models\Produit;
use App\Models\ReceptionFournisseur;
use App\Models\Role;
use App\Models\User;
use App\Models\UtilisationAvoirFournisseur;
use App\Services\MouvementStockService;
use App\Services\MouvementsComptablesOdishaService;
use App\Services\RapportFinancierService;
use App\Services\ReceptionFournisseurService;
use App\Services\TvaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RetourFournisseurTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v5/entreprise/receptions-fournisseur';

    private ReceptionFournisseur $reception;

    private Configuration $configuration;

    private User $user;

    private int $produitId;

    private array $retour;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-01 10:00:00'));
        $entreprise = Entreprise::create(['nom' => 'Boutique', 'regime_fiscal' => 'RSI']);
        $this->activerLicence($entreprise->id);
        $role = Role::create(['nom' => 'Administrateur', 'slug' => 'admin', 'est_systeme' => true]);
        $this->user = $this->utilisateur($entreprise, $role, 'retour@example.test');
        Sanctum::actingAs($this->user);
        $this->configuration = Configuration::create(['tva_activee' => true, 'taux_tva_defaut' => 18, 'autoriser_stock_negatif' => false]);
        $categorie = CategorieProduit::create(['nom' => 'Articles']);
        $produit = Produit::create(['categorie_id' => $categorie->id, 'nom' => 'Article', 'prix_achat' => 100, 'prix_vente' => 150]);
        $this->produitId = $produit->id;
        $fournisseur = Fournisseur::create(['nom' => 'Fournisseur']);
        $entrepot = Entrepot::create(['nom' => 'Entrepôt']);
        $this->reception = app(ReceptionFournisseurService::class)->creer([
            'entreprise_id' => $entreprise->id, 'fournisseur_id' => $fournisseur->id, 'entrepot_id' => $entrepot->id,
            'user_id' => $this->user->id,
            'lignes' => [['produit_id' => $produit->id, 'quantite' => 5, 'prix_achat_unitaire' => 100]],
        ]);
        $this->travel(1)->days();
        $this->retour = [
            'id_local' => (string) Str::uuid(), 'date_avoir' => '2026-12-02', 'motif' => 'Article endommagé',
            'reference_avoir' => 'AV-1', 'montant_ht' => '200.00', 'tva_montant' => '36.00',
            'lignes' => [['ligne_reception_fournisseur_id' => $this->reception->lignes()->firstOrFail()->id, 'quantite' => 2]],
        ];
    }

    public function test_retour_reduit_stock_dette_et_tva_sans_creer_de_paiement(): void
    {
        $route = self::ENDPOINT.'/'.$this->reception->id;
        $retour = $this->postJson($route.'/retours', $this->retour)->assertCreated()
            ->assertJsonPath('data.montant_impute', '236.00')->json('data');
        $this->assertStringStartsWith('RFO-', $retour['numero']);
        $this->postJson($route.'/retours', $this->retour)->assertOk()->assertJsonPath('data.id', $retour['id']);
        $this->assertDatabaseCount('retours_fournisseur', 1);
        $this->assertDatabaseHas('mouvements_stock', ['type' => 'sortie', 'source_type' => 'retour_fournisseur', 'source_id' => $retour['id'], 'quantite' => 2]);
        $this->assertDatabaseHas('stocks', ['produit_id' => $this->produitId, 'quantite' => 3]);
        $this->assertDatabaseCount('mouvements_tresorerie', 0);
        $this->getJson($route)->assertOk()->assertJsonPath('data.montant_paye', '0.00')
            ->assertJsonPath('data.montant_restant', 354)->assertJsonPath('data.lignes.0.quantite_retournee', 2)
            ->assertJsonPath('data.retours.0.id', $retour['id'])->assertJsonPath('data.retours.0.lignes.0.quantite', 2);
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('totals.total_reste', 354);
        $this->getJson(self::ENDPOINT.'/sync?updated_since=2026-12-02T10%3A00%3A00.000000Z')->assertOk()
            ->assertJsonPath('data.0.montant_avoirs_imputes', '236.00');

        $tva = app(TvaService::class)->calculerPeriode($this->user->entreprise_id, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
        $this->assertSame(54.0, $tva['tva_deductible_achats']);
        $exercice = new ExerciceComptable([
            'entreprise_id' => $this->user->entreprise_id, 'date_debut' => '2026-12-01', 'date_fin' => '2026-12-31',
        ]);
        $proposition = app(MouvementsComptablesOdishaService::class)->proposer($exercice, 'XOF');
        $ecritures = collect($proposition['mouvements'])->keyBy('compte_syscohada');
        $this->assertSame('236.00', $ecritures['401']['debit']);
        $this->assertSame('200.00', $ecritures['601']['credit']);
        $this->assertSame('36.00', $ecritures['4452']['credit']);
        $this->assertEquals($ecritures->sum('debit'), $ecritures->sum('credit'));

        $paiement = ['montant' => 354.01, 'mode_paiement' => 'especes', 'date_paiement' => '2026-12-02'];
        $this->postJson($route.'/paiements', $paiement)->assertUnprocessable()->assertJsonValidationErrors('montant');
        $this->postJson($route.'/paiements', [...$paiement, 'montant' => 354])->assertCreated();
        $this->getJson($route)->assertOk()->assertJsonPath('data.statut_paiement', 'payee');
    }

    public function test_quantite_non_retournable_ou_stock_insuffisant_ne_modifient_pas_la_reception(): void
    {
        $route = self::ENDPOINT.'/'.$this->reception->id.'/retours';
        $this->postJson($route, $this->retour)->assertCreated();
        $autreRetour = [...$this->retour, 'id_local' => (string) Str::uuid()];
        $autreRetour['lignes'][0]['quantite'] = 4;
        $this->postJson($route, $autreRetour)->assertUnprocessable()->assertJsonValidationErrors('lignes');

        $this->configuration->update(['autoriser_stock_negatif' => true]);
        app(MouvementStockService::class)->appliquer([
            'entreprise_id' => $this->user->entreprise_id, 'user_id' => $this->user->id, 'produit_id' => $this->produitId,
            'entrepot_id' => $this->reception->entrepot_id, 'type' => 'sortie', 'quantite' => 2,
        ]);
        $this->postJson($route, [...$this->retour, 'id_local' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('lignes');
        $this->assertDatabaseCount('retours_fournisseur', 1);
        $this->assertDatabaseHas('stocks', ['produit_id' => $this->produitId, 'quantite' => 1]);
        $this->assertSame('236.00', $this->reception->refresh()->montant_avoirs_imputes);
    }

    public function test_retour_apres_paiement_integral_conserve_un_credit_fournisseur(): void
    {
        $route = self::ENDPOINT.'/'.$this->reception->id;
        $this->postJson($route.'/paiements', [
            'montant' => 590, 'mode_paiement' => 'especes', 'date_paiement' => '2026-12-02',
        ])->assertCreated();
        $this->postJson($route.'/retours', $this->retour)->assertCreated()
            ->assertJsonPath('data.montant_impute', '0.00')->assertJsonPath('data.credit_disponible', 236);

        $this->getJson($route)->assertOk()->assertJsonPath('data.montant_paye', '590.00')
            ->assertJsonPath('data.montant_restant', 0)->assertJsonPath('data.statut_paiement', 'payee');
        $this->assertDatabaseCount('mouvements_tresorerie', 1);
    }

    public function test_credit_impute_sur_une_autre_reception_solde_la_dette_sans_mouvement_de_caisse(): void
    {
        $autreFournisseur = Fournisseur::create(['nom' => 'Autre fournisseur']);
        $autreReception = $this->creerReceptionCible('Autre fournisseur', $autreFournisseur->id);
        $cible = $this->creerReceptionCible('Facture D-001');
        foreach (range(1, 6) as $index) {
            $this->creerReceptionCible('Facture D-00'.($index + 1));
        }
        $retour = $this->retourAvecCredit();
        $endpoint = '/api/v5/entreprise/retours-fournisseur/'.$retour['id'];
        $this->getJson($endpoint.'/receptions-imputables')->assertOk()->assertJsonCount(6, 'data')->assertJsonPath('meta.total', 7);
        $this->getJson($endpoint.'/receptions-imputables?page=2')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $cible->id);
        $this->getJson($endpoint.'/receptions-imputables?recherche=D-001')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.montant_restant', 118);

        $this->travel(1)->days();
        $donnees = [
            'id_local' => (string) Str::uuid(), 'type' => 'imputation', 'reception_fournisseur_id' => $cible->id,
            'date_operation' => '2026-12-03', 'montant' => '118.00',
        ];
        $this->postJson($endpoint.'/utilisations', [...$donnees, 'reception_fournisseur_id' => $autreReception->id])
            ->assertUnprocessable()->assertJsonValidationErrors('reception_fournisseur_id');
        $this->postJson($endpoint.'/utilisations', [...$donnees, 'reception_fournisseur_id' => $this->reception->id])
            ->assertUnprocessable()->assertJsonValidationErrors('reception_fournisseur_id');
        $this->postJson($endpoint.'/utilisations', [...$donnees, 'montant' => '118.01'])
            ->assertUnprocessable()->assertJsonValidationErrors('montant');
        $this->postJson($endpoint.'/utilisations', [...$donnees, 'date_operation' => '2026-12-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('date_operation');

        $id = $this->postJson($endpoint.'/utilisations', $donnees)->assertCreated()->json('data.id');
        $this->postJson($endpoint.'/utilisations', $donnees)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson($endpoint.'/utilisations', [...$donnees, 'montant' => 100])->assertConflict();
        $this->assertDatabaseCount('utilisations_avoir_fournisseur', 1);
        $this->assertDatabaseCount('mouvements_tresorerie', 1);
        $this->assertDatabaseCount('mouvements_stock', 10);
        $this->getJson(self::ENDPOINT.'/'.$cible->id)->assertOk()->assertJsonPath('data.montant_restant', 0)
            ->assertJsonPath('data.montant_paye', '0.00')->assertJsonPath('data.statut_paiement', 'payee')
            ->assertJsonPath('data.imputations_avoirs.0.numero_avoir', $retour['numero']);
        $this->getJson(self::ENDPOINT.'/'.$this->reception->id)->assertOk()->assertJsonPath('data.retours.0.credit_disponible', 118)
            ->assertJsonPath('data.retours.0.utilisations.0.reception.reference_facture', 'Facture D-001');
        $this->getJson(self::ENDPOINT.'/sync?updated_since=2026-12-03')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.montant_avoirs_imputes', '118.00');
    }

    public function test_remboursement_partiel_ajoute_une_entree_de_tresorerie_et_solde_le_credit_une_seule_fois(): void
    {
        $retour = $this->retourAvecCredit();
        $endpoint = '/api/v5/entreprise/retours-fournisseur/'.$retour['id'];
        $compte = CompteTresorerie::where('type', 'banque')->firstOrFail();
        $autreDevise = CompteTresorerie::create(['libelle' => 'Compte EUR', 'type' => 'banque', 'devise' => 'EUR', 'actif' => true]);
        $desactive = CompteTresorerie::create(['libelle' => 'Compte fermé', 'type' => 'banque', 'devise' => 'XOF', 'actif' => false]);
        $this->getJson($endpoint.'/comptes-remboursement')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonMissing(['libelle' => $autreDevise->libelle])->assertJsonMissing(['libelle' => $desactive->libelle]);
        $donnees = [
            'id_local' => (string) Str::uuid(), 'type' => 'remboursement', 'compte_tresorerie_id' => $compte->id,
            'date_operation' => '2026-12-02', 'montant' => '75.25', 'reference' => 'VIR-158',
        ];
        $this->postJson($endpoint.'/utilisations', [...$donnees, 'compte_tresorerie_id' => $autreDevise->id])
            ->assertUnprocessable()->assertJsonValidationErrors('compte_tresorerie_id');
        $this->postJson($endpoint.'/utilisations', [...$donnees, 'compte_tresorerie_id' => $desactive->id])
            ->assertUnprocessable()->assertJsonValidationErrors('compte_tresorerie_id');
        $id = $this->postJson($endpoint.'/utilisations', $donnees)->assertCreated()->json('data.id');
        $this->postJson($endpoint.'/utilisations', $donnees)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson($endpoint.'/utilisations', [...$donnees, 'id_local' => (string) Str::uuid(), 'montant' => '160.76'])
            ->assertUnprocessable()->assertJsonValidationErrors('montant');
        $this->assertDatabaseHas('mouvements_tresorerie', [
            'source_type' => UtilisationAvoirFournisseur::SOURCE_REMBOURSEMENT, 'source_id' => $id, 'sens' => 'entree',
            'compte_tresorerie_id' => $compte->id, 'montant' => 75.25, 'reference' => 'VIR-158',
        ]);
        $this->assertDatabaseCount('mouvements_tresorerie', 2);
        $this->getJson(self::ENDPOINT.'/'.$this->reception->id)->assertOk()->assertJsonPath('data.montant_paye', '590.00')
            ->assertJsonPath('data.retours.0.credit_disponible', 160.75)
            ->assertJsonPath('data.retours.0.utilisations.0.compte.libelle', $compte->libelle);
        $situation = app(RapportFinancierService::class)->situationPatrimoniale($this->user->entreprise_id);
        $this->assertSame(160.75, $situation['credits_fournisseurs_disponibles']);

        $exercice = new ExerciceComptable([
            'entreprise_id' => $this->user->entreprise_id, 'date_debut' => '2026-12-01', 'date_fin' => '2026-12-31',
        ]);
        $ecritures = collect(app(MouvementsComptablesOdishaService::class)->proposer($exercice, 'XOF')['mouvements'])->keyBy('compte_syscohada');
        $this->assertSame('75.25', $ecritures['521']['debit']);
        $this->assertSame('665.25', $ecritures['401']['credit']);
        $this->assertSame('36.00', $ecritures['4452']['credit']);
        $this->assertEquals($ecritures->sum('debit'), $ecritures->sum('credit'));

        $this->postJson($endpoint.'/utilisations', [...$donnees, 'id_local' => (string) Str::uuid(), 'montant' => '160.75'])->assertCreated();
        $this->getJson(self::ENDPOINT.'/'.$this->reception->id)->assertOk()->assertJsonPath('data.retours.0.credit_disponible', 0);
    }

    public function test_credit_fournisseur_isole_par_entreprise_et_protege_par_la_permission_de_reglement(): void
    {
        $retour = $this->retourAvecCredit();
        $endpoint = '/api/v5/entreprise/retours-fournisseur/'.$retour['id'];
        $donnees = [
            'id_local' => (string) Str::uuid(), 'type' => 'imputation', 'reception_fournisseur_id' => 1,
            'date_operation' => '2026-12-02', 'montant' => 1,
        ];
        $autreEntreprise = Entreprise::create(['nom' => 'Autre entreprise', 'regime_fiscal' => 'RSI']);
        $this->activerLicence($autreEntreprise->id);
        Sanctum::actingAs($this->utilisateur($autreEntreprise, $this->user->role, 'credit-autre@example.test'));
        $this->getJson($endpoint.'/receptions-imputables')->assertNotFound();
        $this->getJson($endpoint.'/comptes-remboursement')->assertNotFound();
        $this->postJson($endpoint.'/utilisations', $donnees)->assertNotFound();

        $role = Role::create(['entreprise_id' => $this->user->entreprise_id, 'nom' => 'Lecture seule', 'slug' => 'lecture', 'est_systeme' => false]);
        $permission = Permission::firstOrCreate(['code' => 'reception.view'], ['nom' => 'Voir les réceptions', 'module' => 'fournisseur']);
        $role->permissions()->attach($permission->id);
        Sanctum::actingAs($this->utilisateur($this->user->entreprise, $role, 'credit-lecture@example.test'));
        $this->getJson(self::ENDPOINT.'/'.$this->reception->id)->assertOk();
        $this->postJson($endpoint.'/utilisations', $donnees)->assertForbidden();
        $this->assertDatabaseCount('utilisations_avoir_fournisseur', 0);
    }

    public function test_justificatifs_distincts_par_operation_et_isoles_par_entreprise(): void
    {
        $disque = Storage::fake('justificatifs');
        $route = self::ENDPOINT.'/'.$this->reception->id;
        $idRetour = $this->postJson($route.'/retours', $this->retour)->assertCreated()->json('data.id');
        $routeReception = $route.'/justificatif';
        $routeRetour = '/api/v5/entreprise/retours-fournisseur/'.$idRetour.'/justificatif';
        $idFacture = $this->joindre($routeReception, 'facture.pdf');
        $idAvoir = $this->joindre($routeRetour, 'avoir.pdf');
        $this->assertNotSame($idFacture, $idAvoir);
        $document = DocumentJustificatif::findOrFail($idAvoir);
        $this->assertSame($this->user->entreprise_id.'/2026', dirname($document->chemin));
        $this->deleteJson($routeReception.'/'.$idAvoir)->assertNotFound();
        $this->get($routeRetour.'/fichier')->assertDownload('avoir.pdf');
        $this->deleteJson($routeRetour.'/'.$idAvoir)->assertNoContent();
        $this->getJson($routeRetour)->assertOk()->assertJsonPath('data', null);
        $disque->assertExists($document->chemin);
        $idRemplacement = $this->joindre($routeRetour, 'avoir-corrige.pdf');
        $this->getJson($routeRetour)->assertOk()->assertJsonPath('data.id', $idRemplacement);
        $this->getJson($routeReception)->assertOk()->assertJsonPath('data.id', $idFacture);

        $autreEntreprise = Entreprise::create(['nom' => 'Autre boutique', 'regime_fiscal' => 'RSI']);
        $this->activerLicence($autreEntreprise->id);
        Sanctum::actingAs($this->utilisateur($autreEntreprise, $this->user->role, 'autre@example.test'));
        $this->postJson($route.'/retours', [...$this->retour, 'id_local' => (string) Str::uuid()])->assertNotFound();
        $this->getJson($routeReception)->assertNotFound();
        $this->getJson($routeRetour.'/fichier')->assertNotFound();
    }

    private function utilisateur(Entreprise $entreprise, Role $role, string $email): User
    {
        return User::create([
            'entreprise_id' => $entreprise->id, 'role_id' => $role->id, 'nom' => 'Utilisateur',
            'email' => $email, 'password' => 'test', 'actif' => true,
        ]);
    }

    private function creerReceptionCible(string $reference, ?int $fournisseurId = null): ReceptionFournisseur
    {
        return app(ReceptionFournisseurService::class)->creer([
            'entreprise_id' => $this->user->entreprise_id, 'fournisseur_id' => $fournisseurId ?? $this->reception->fournisseur_id,
            'entrepot_id' => $this->reception->entrepot_id, 'user_id' => $this->user->id, 'reference_facture' => $reference,
            'lignes' => [['produit_id' => $this->produitId, 'quantite' => 1, 'prix_achat_unitaire' => 100]],
        ]);
    }

    private function retourAvecCredit(): array
    {
        $route = self::ENDPOINT.'/'.$this->reception->id;
        $this->postJson($route.'/paiements', [
            'montant' => 590, 'mode_paiement' => 'especes', 'date_paiement' => '2026-12-02',
        ])->assertCreated();

        return $this->postJson($route.'/retours', $this->retour)->assertCreated()->json('data');
    }

    private function joindre(string $route, string $nom): int
    {
        $simule = UploadedFile::fake()->createWithContent($nom, "%PDF-1.4\n{$nom}\n%%EOF");
        $fichier = new UploadedFile($simule->getPathname(), $nom, 'application/pdf', UPLOAD_ERR_OK, true);

        return $this->post($route, ['fichier' => $fichier], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }
}
