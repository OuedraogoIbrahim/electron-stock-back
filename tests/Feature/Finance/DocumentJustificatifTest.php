<?php

namespace Tests\Feature\Finance;

use App\Models\CategorieDepense;
use App\Models\Depense;
use App\Models\DocumentJustificatif;
use App\Models\Entreprise;
use App\Models\JournalActivite;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DocumentJustificatifTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\nJustificatif de test\n%%EOF";

    private function comptable(string $email, ?int $entrepriseId = null, ?Role $role = null): User
    {
        $entrepriseId ??= Entreprise::create(['nom' => 'Boutique '.$email, 'regime_fiscal' => 'RSI'])->id;
        $this->activerLicence($entrepriseId);
        $role ??= Role::whereNull('entreprise_id')->where('slug', 'comptable')->firstOrFail();
        $user = User::create([
            'entreprise_id' => $entrepriseId, 'role_id' => $role->id, 'nom' => 'Compte de test',
            'email' => $email, 'password' => 'finance-test', 'actif' => true,
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function depense(User $user, string $numero = 'DEP-202612-0001'): string
    {
        $categorie = CategorieDepense::create(['nom' => 'Loyer', 'code_syscohada' => '622']);
        $depense = Depense::create([
            'numero' => $numero, 'date_depense' => '2026-11-30', 'categorie_depense_id' => $categorie->id,
            'libelle' => 'Loyer', 'montant_ht' => 100, 'montant_ttc' => 100, 'statut' => 'validee',
            'mode_paiement' => 'credit', 'user_id' => $user->id,
        ]);

        return '/api/v5/entreprise/depenses/'.$depense->id;
    }

    private function envoyer(string $route, string $contenu = self::PDF, string $nom = 'facture.pdf', ?string $idDepot = null): TestResponse
    {
        $simule = UploadedFile::fake()->createWithContent($nom, $contenu);
        $fichier = new UploadedFile($simule->getPathname(), $nom, 'application/pdf', UPLOAD_ERR_OK, true);

        $donnees = ['fichier' => $fichier];
        if ($idDepot !== null) {
            $donnees['id_depot'] = $idDepot;
        }

        return $this->post($route, $donnees, ['Accept' => 'application/json']);
    }

    public function test_un_justificatif_est_archive_sur_disque_et_rejouable(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $this->travelTo(CarbonImmutable::parse('2026-12-03'));
        $disque = Storage::fake('justificatifs');
        $user = $this->comptable('depot@example.test');
        $depense = $this->depense($user);
        $route = $depense.'/justificatif';

        $this->getJson($route)->assertOk()->assertJsonPath('data', null);
        $this->getJson($route.'/fichier')->assertNotFound();
        $id = $this->envoyer($route)->assertCreated()
            ->assertJsonPath('data.nom', 'facture.pdf')
            ->assertJsonPath('data.user_id', $user->id)
            ->assertJsonPath('data.conserver_jusqu_au', '2036-12-31')
            ->assertJsonPath('data.sha256', hash('sha256', self::PDF))
            ->assertJsonMissingPath('data.chemin')->json('data.id');

        $document = DocumentJustificatif::findOrFail($id);
        $this->assertSame($user->entreprise_id.'/2026', dirname($document->chemin));
        $this->assertSame(self::PDF, $disque->get($document->chemin));
        $this->envoyer($route, self::PDF, 'autre-nom.pdf')->assertOk()->assertJsonPath('data.id', $id);
        $this->envoyer($route, self::PDF.' autre dépôt')->assertConflict();
        $this->assertCount(1, $disque->allFiles());
        $this->assertSame(1, JournalActivite::where('entite_type', 'DocumentJustificatif')->where('action', 'create')->count());

        $this->deleteJson($depense)->assertOk();
        $this->getJson($route)->assertOk()->assertJsonPath('data.id', $id);
        $reponse = $this->get($route.'/fichier')->assertOk()->assertDownload('facture.pdf');
        $this->assertSame(self::PDF, $reponse->streamedContent());
        $this->assertDatabaseHas('journal_activites', [
            'entreprise_id' => $user->entreprise_id, 'user_id' => $user->id, 'entite_type' => 'DocumentJustificatif',
            'entite_id' => $id, 'action' => 'download',
        ]);
        $disque->put($document->chemin, self::PDF.' altéré');
        $this->getJson($route.'/fichier')->assertConflict();
    }

    public function test_les_justificatifs_sont_controles_et_cloisonnes_par_entreprise(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $disque = Storage::fake('justificatifs');
        $user = $this->comptable('auteur@example.test');
        $route = $this->depense($user).'/justificatif';

        $this->envoyer($route, 'Texte déguisé en PDF.')->assertUnprocessable()->assertJsonValidationErrors('fichier');
        $this->assertSame([], $disque->allFiles());
        $this->comptable('autre-entreprise@example.test');
        $this->getJson($route)->assertNotFound();
        $this->envoyer($route)->assertNotFound();
        $this->getJson($route.'/fichier')->assertNotFound();

        Sanctum::actingAs($user);
        $id = $this->envoyer($route)->assertCreated()->json('data.id');
        $this->comptable('suppression-externe@example.test');
        $this->deleteJson($route.'/'.$id)->assertNotFound();

        Sanctum::actingAs($user);
        $role = Role::create(['entreprise_id' => $user->entreprise_id, 'nom' => 'Lecture finance', 'slug' => 'lecture-finance']);
        $role->permissions()->attach(Permission::where('code', 'depense.view')->firstOrFail());
        $this->comptable('lecture@example.test', $user->entreprise_id, $role);
        $this->getJson($route)->assertOk();
        $this->get($route.'/fichier')->assertOk();
        $this->envoyer($route)->assertForbidden();
        $this->deleteJson($route.'/'.$id)->assertForbidden();
    }

    public function test_le_filtre_justificatif_s_applique_avant_la_pagination_et_aux_totaux(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        Storage::fake('justificatifs');
        $user = $this->comptable('filtre@example.test');
        $avec = (int) basename($this->depense($user));
        $sans = (int) basename($this->depense($user, 'DEP-202612-0002'));
        $base = '/api/v5/entreprise/depenses';
        $this->envoyer("$base/$avec/justificatif")->assertCreated();

        $this->getJson($base.'?justificatif=avec&per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('statistiques.count', 1)
            ->assertJsonPath('data.0.id', $avec)->assertJsonPath('data.0.justificatif_exists', true);
        $this->getJson($base.'?justificatif=sans&per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('statistiques.count', 1)
            ->assertJsonPath('data.0.id', $sans)->assertJsonPath('data.0.justificatif_exists', false);
        $this->getJson($base)->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($base.'/justificatifs/sync')->assertOk()->assertJsonPath('data', [$avec]);
        $this->comptable('filtre-externe@example.test');
        $this->getJson($base.'?justificatif=avec')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($base.'/justificatifs/sync')->assertOk()->assertJsonPath('data', []);
    }

    public function test_le_reclassement_utilise_l_annee_de_la_depense_et_conserve_le_fichier(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $this->travelTo(CarbonImmutable::parse('2027-01-15'));
        $disque = Storage::fake('justificatifs');
        $user = $this->comptable('classement@example.test');
        $route = $this->depense($user).'/justificatif';
        $id = $this->envoyer($route)->assertCreated()->json('data.id');
        $document = DocumentJustificatif::findOrFail($id);
        $nouveau = $document->chemin;
        $ancien = $user->entreprise_id.'/'.basename($nouveau);
        $this->assertSame($user->entreprise_id.'/2026', dirname($nouveau));
        $disque->move($nouveau, $ancien);
        $document->update(['chemin' => $ancien]);

        $this->artisan('justificatifs:classer-par-annee')->assertSuccessful();
        $this->assertSame($nouveau, $document->refresh()->chemin);
        $this->assertSame(self::PDF, $disque->get($nouveau));
        $disque->assertMissing($ancien);
        $this->artisan('justificatifs:classer-par-annee')->assertSuccessful();
        $this->get($route.'/fichier')->assertOk()->assertDownload('facture.pdf');
    }

    public function test_supprimer_un_justificatif_libere_la_depense_et_conserve_l_historique(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $disque = Storage::fake('justificatifs');
        $user = $this->comptable('remplacement@example.test');
        $depense = $this->depense($user);
        $route = $depense.'/justificatif';
        $idDepot = (string) Str::uuid();
        $id = $this->envoyer($route, idDepot: $idDepot)->assertCreated()->json('data.id');
        $document = DocumentJustificatif::findOrFail($id);
        $this->envoyer($route, idDepot: $idDepot)->assertOk()->assertJsonPath('data.id', $id);

        $autreDepense = $this->depense($user, 'DEP-202612-0002');
        $this->deleteJson($autreDepense.'/justificatif/'.$id)->assertNotFound();
        $this->deleteJson($route.'/'.$id)->assertNoContent();
        $this->getJson($route)->assertOk()->assertJsonPath('data', null);
        $this->getJson($route.'/fichier')->assertNotFound();
        $this->assertSoftDeleted($document);
        $this->assertSame(self::PDF, $disque->get($document->chemin));
        $this->assertDatabaseHas('journal_activites', [
            'entreprise_id' => $user->entreprise_id, 'user_id' => $user->id, 'entite_type' => 'DocumentJustificatif',
            'entite_id' => $id, 'action' => 'delete',
        ]);
        $this->getJson('/api/v5/entreprise/depenses?justificatif=avec')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v5/entreprise/depenses?justificatif=sans')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v5/entreprise/depenses/justificatifs/sync')->assertOk()->assertJsonPath('data', []);
        $this->envoyer($route, idDepot: $idDepot)->assertGone();

        $nouveauPdf = self::PDF.' reçu de remplacement';
        $nouveauId = $this->envoyer($route, $nouveauPdf, 'remplacement.pdf', (string) Str::uuid())
            ->assertCreated()->json('data.id');
        $this->assertNotSame($id, $nouveauId);
        $this->deleteJson($route.'/'.$id)->assertNoContent();
        $this->getJson($route)->assertOk()->assertJsonPath('data.id', $nouveauId);
        $this->getJson($route.'/fichier?document_id='.$id)->assertConflict();
        $this->get($route.'/fichier?document_id='.$nouveauId)->assertDownload('remplacement.pdf');
        $this->assertCount(2, $disque->allFiles());
        $this->assertSame(1, JournalActivite::where('entite_type', 'DocumentJustificatif')->where('action', 'delete')->count());
        $this->getJson('/api/v5/entreprise/depenses/justificatifs/sync')->assertOk()
            ->assertJsonPath('justificatifs.0.id', $nouveauId)->assertJsonCount(1, 'justificatifs');
    }
}
