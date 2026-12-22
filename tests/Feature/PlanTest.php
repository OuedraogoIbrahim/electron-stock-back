<?php

namespace Tests\Feature;

use App\Models\CategorieDepense;
use App\Models\CompteTresorerie;
use App\Models\Configuration;
use App\Models\Entreprise;
use App\Models\Licence;
use App\Models\MouvementTresorerie;
use App\Models\ParametrePlan;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SuperAdmin;
use App\Models\User;
use App\Services\AiChatService;
use App\Services\LicenceService;
use App\Services\PlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlanTest extends TestCase
{
    use RefreshDatabase;

    private function creerEntrepriseAvecAdmin(string $plan = 'pro', string $suffixe = 'plan'): array
    {
        $entreprise = Entreprise::create([
            'nom' => 'Entreprise '.$suffixe,
            'email' => $suffixe.'@example.test',
            'actif' => true,
        ]);
        Configuration::create(['entreprise_id' => $entreprise->id]);
        $this->activerLicence($entreprise->id, null, $plan);

        $role = Role::create([
            'entreprise_id' => $entreprise->id,
            'nom' => 'Administrateur',
            'slug' => 'admin',
            'est_systeme' => true,
        ]);

        $admin = User::create([
            'entreprise_id' => $entreprise->id,
            'role_id' => $role->id,
            'nom' => 'Admin',
            'prenom' => 'Test',
            'email' => $suffixe.'-admin@example.test',
            'password' => 'secret123',
            'actif' => true,
        ]);

        return [$entreprise, $admin, $role];
    }

    private function cleDeTest(): void
    {
        $paire = sodium_crypto_sign_keypair();
        config([
            'licence.private_key' => base64_encode(sodium_crypto_sign_secretkey($paire)),
            'licence.public_key' => base64_encode(sodium_crypto_sign_publickey($paire)),
        ]);
    }

    public function test_les_anciens_plans_sont_normalises_et_les_inconnus_tombent_en_pro(): void
    {
        $plans = app(PlanService::class);

        $this->assertSame('pro', $plans->normaliser('standard'));
        $this->assertSame('business', $plans->normaliser('premium'));
        $this->assertSame('business', $plans->normaliser('entreprise'));
        $this->assertSame('pro', $plans->normaliser('formule-inconnue'));
        $this->assertSame('essai', $plans->normaliser('essai'));
        $this->assertSame(3, $plans->limites('pro')['entrepots']);
        $this->assertNull($plans->limites('business')['entrepots']);
        $this->assertSame(300, $plans->limites('business')['messages_ia_mois']);
    }

    public function test_le_payload_signe_contient_le_plan_normalise_les_fonctionnalites_et_les_limites(): void
    {
        $this->cleDeTest();
        [$entreprise] = $this->creerEntrepriseAvecAdmin('pro', 'payload');

        $service = app(LicenceService::class);
        $donnees = $service->verifier($entreprise->id, 'machine-1', 'Caisse 1', '1.0.0');
        $payload = $service->verifierJeton($donnees['jeton']);

        $this->assertNotNull($payload);
        $this->assertSame('pro', $payload['plan']);
        $this->assertFalse($payload['fonctionnalites']['comptabilite']);
        $this->assertTrue($payload['fonctionnalites']['tresorerie']);
        $this->assertFalse($payload['fonctionnalites']['inventaire_physique']);
        $this->assertFalse($payload['fonctionnalites']['ia']);
        $this->assertSame(3, $payload['limites']['entrepots']);
        $this->assertSame(3, $payload['limites']['utilisateurs']);

        Licence::where('entreprise_id', $entreprise->id)->update(['plan' => 'premium']);
        $payloadBusiness = $service->verifierJeton($service->signer(
            $service->construirePayload($entreprise->id)
        ));

        $this->assertSame('business', $payloadBusiness['plan']);
        $this->assertTrue($payloadBusiness['fonctionnalites']['comptabilite']);
        $this->assertTrue($payloadBusiness['fonctionnalites']['tresorerie']);
        $this->assertTrue($payloadBusiness['fonctionnalites']['ia']);
        $this->assertNull($payloadBusiness['limites']['entrepots']);
        $this->assertSame(300, $payloadBusiness['limites']['messages_ia_mois']);
    }

    public function test_le_plan_pro_bloque_comptabilite_inventaire_physique_et_ia(): void
    {
        [, $admin] = $this->creerEntrepriseAvecAdmin('pro', 'pro-blocage');
        Sanctum::actingAs($admin);

        $this->getJson('/api/v5/entreprise/depenses')
            ->assertForbidden()
            ->assertJsonPath('error', 'PLAN_FEATURE_LOCKED')
            ->assertJsonPath('fonctionnalite', 'comptabilite');

        $this->getJson('/api/v5/entreprise/inventaires')
            ->assertForbidden()
            ->assertJsonPath('error', 'PLAN_FEATURE_LOCKED')
            ->assertJsonPath('fonctionnalite', 'inventaire_physique');

        $this->getJson('/api/v5/entreprise/reports/financier?periode=mois')
            ->assertForbidden()
            ->assertJsonPath('error', 'PLAN_FEATURE_LOCKED');

        $this->postJson('/api/v5/entreprise/ai/chat', [
            'messages' => [['role' => 'user', 'content' => 'Bonjour']],
        ])->assertForbidden()
            ->assertJsonPath('error', 'PLAN_FEATURE_LOCKED')
            ->assertJsonPath('fonctionnalite', 'ia');
    }

    public function test_les_comptes_tresorerie_restent_lisibles_pour_le_pos_en_pro(): void
    {
        [$entreprise, $admin] = $this->creerEntrepriseAvecAdmin('pro', 'pro-pos');
        CompteTresorerie::creerComptesParDefaut($entreprise->id);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v5/entreprise/comptes-tresorerie/options')
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function test_le_plan_pro_inclut_la_tresorerie_sans_debloquer_la_comptabilite(): void
    {
        [$entreprise, $admin] = $this->creerEntrepriseAvecAdmin('pro', 'pro-tresorerie');
        CompteTresorerie::creerComptesParDefaut($entreprise->id);
        Sanctum::actingAs($admin);

        $comptes = $this->getJson('/api/v5/entreprise/comptes-tresorerie')
            ->assertOk()
            ->json('data');
        $this->assertCount(3, $comptes);

        $this->getJson('/api/v5/entreprise/mouvements-tresorerie')->assertOk();

        $this->postJson('/api/v5/entreprise/mouvements-tresorerie', [
            'compte_tresorerie_id' => $comptes[0]['id'],
            'date_mouvement' => now()->toDateString(),
            'sens' => 'entree',
            'montant' => 15000,
            'libelle' => 'Apport initial',
            'type_operation' => 'apport_capital',
        ])->assertCreated();

        $this->getJson('/api/v5/entreprise/depenses')
            ->assertForbidden()
            ->assertJsonPath('error', 'PLAN_FEATURE_LOCKED')
            ->assertJsonPath('fonctionnalite', 'comptabilite');

        $this->getJson('/api/v5/entreprise/declarations-tva')
            ->assertForbidden()
            ->assertJsonPath('error', 'PLAN_FEATURE_LOCKED')
            ->assertJsonPath('fonctionnalite', 'comptabilite');

        $this->getJson('/api/v5/entreprise/immobilisations')
            ->assertForbidden()
            ->assertJsonPath('error', 'PLAN_FEATURE_LOCKED')
            ->assertJsonPath('fonctionnalite', 'comptabilite');
    }

    public function test_le_plan_pro_limite_les_entrepots_actifs_a_trois(): void
    {
        [, $admin] = $this->creerEntrepriseAvecAdmin('pro', 'pro-entrepots');
        Sanctum::actingAs($admin);

        foreach (['Un', 'Deux', 'Trois'] as $nom) {
            $this->postJson('/api/v5/entreprise/entrepots', ['nom' => $nom, 'actif' => true])
                ->assertCreated();
        }

        $this->postJson('/api/v5/entreprise/entrepots', ['nom' => 'Quatre', 'actif' => true])
            ->assertForbidden()
            ->assertJsonPath('error', 'PLAN_LIMIT_REACHED')
            ->assertJsonPath('ressource', 'entrepots')
            ->assertJsonPath('limite', 3);

        $inactif = $this->postJson('/api/v5/entreprise/entrepots', ['nom' => 'Inactif', 'actif' => false])
            ->assertCreated()
            ->json('data');

        $this->putJson("/api/v5/entreprise/entrepots/{$inactif['id']}", ['actif' => true])
            ->assertForbidden()
            ->assertJsonPath('error', 'PLAN_LIMIT_REACHED');
    }

    public function test_le_plan_pro_limite_les_utilisateurs_actifs_a_trois(): void
    {
        [, $admin, $role] = $this->creerEntrepriseAvecAdmin('pro', 'pro-users');
        Sanctum::actingAs($admin);

        $creer = fn (string $email) => $this->postJson('/api/v5/entreprise/utilisateurs', [
            'nom' => 'Collaborateur',
            'email' => $email,
            'password' => 'secret123',
            'role_id' => $role->id,
        ]);

        $creer('deux@example.test')->assertCreated();
        $creer('trois@example.test')->assertCreated();
        $creer('quatre@example.test')
            ->assertForbidden()
            ->assertJsonPath('error', 'PLAN_LIMIT_REACHED')
            ->assertJsonPath('ressource', 'utilisateurs')
            ->assertJsonPath('limite', 3);

        $second = User::where('email', 'deux@example.test')->firstOrFail();
        $this->deleteJson("/api/v5/entreprise/utilisateurs/{$second->id}")->assertOk();
        $quatre = $creer('quatre@example.test')->assertCreated()->json('data');

        $this->putJson("/api/v5/entreprise/utilisateurs/{$second->id}", ['actif' => true])
            ->assertForbidden()
            ->assertJsonPath('error', 'PLAN_LIMIT_REACHED');
        $this->assertNotNull($quatre);
    }

    public function test_le_plan_business_est_illimite_et_accede_a_tout(): void
    {
        [, $admin, $role] = $this->creerEntrepriseAvecAdmin('business', 'business');
        $permission = Permission::create([
            'code' => 'inventaire.view',
            'nom' => 'Consulter les inventaires',
            'module' => 'inventaire',
        ]);
        $role->permissions()->attach($permission->id);
        Sanctum::actingAs($admin);

        foreach (['Un', 'Deux', 'Trois', 'Quatre'] as $nom) {
            $this->postJson('/api/v5/entreprise/entrepots', ['nom' => $nom, 'actif' => true])
                ->assertCreated();
        }

        foreach (['deux', 'trois', 'quatre', 'cinq'] as $suffixe) {
            $this->postJson('/api/v5/entreprise/utilisateurs', [
                'nom' => 'Collaborateur',
                'email' => $suffixe.'@example.test',
                'password' => 'secret123',
                'role_id' => $role->id,
            ])->assertCreated();
        }

        $this->getJson('/api/v5/entreprise/depenses')->assertOk();
        $this->getJson('/api/v5/entreprise/inventaires')->assertOk();
    }

    public function test_l_essai_donne_les_fonctionnalites_business_mais_les_limites_pro(): void
    {
        [, $admin] = $this->creerEntrepriseAvecAdmin('essai', 'essai-limites');
        Sanctum::actingAs($admin);

        $this->getJson('/api/v5/entreprise/depenses')->assertOk();

        foreach (['Un', 'Deux', 'Trois'] as $nom) {
            $this->postJson('/api/v5/entreprise/entrepots', ['nom' => $nom, 'actif' => true])
                ->assertCreated();
        }

        $this->postJson('/api/v5/entreprise/entrepots', ['nom' => 'Quatre', 'actif' => true])
            ->assertForbidden()
            ->assertJsonPath('error', 'PLAN_LIMIT_REACHED');
    }

    public function test_register_cree_un_essai_avec_les_nouvelles_regles(): void
    {
        $response = $this->postJson('/api/v5/entreprise/register', [
            'entreprise_nom' => 'Nouvelle Essai',
            'nom' => 'Admin',
            'email' => 'essai-register@example.test',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertCreated();
        $entrepriseId = $response->json('data.entreprise.id');
        $licence = Licence::where('entreprise_id', $entrepriseId)->firstOrFail();

        $this->assertSame('essai', $licence->plan);
        $this->assertSame(3, app(PlanService::class)->limites($licence->plan)['entrepots']);
    }

    public function test_le_quota_ia_business_est_plafonne_a_300_messages_par_mois(): void
    {
        [$entreprise, $admin] = $this->creerEntrepriseAvecAdmin('business', 'business-ia');
        Sanctum::actingAs($admin);
        $periode = now()->format('Y-m');

        DB::table('ai_usages')->insert([
            'entreprise_id' => $entreprise->id,
            'periode' => $periode,
            'messages' => 300,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->mock(AiChatService::class, function ($mock) {
            $mock->shouldReceive('chat')->once()->andReturn([
                'reply' => 'Bonjour',
                'actions' => [],
            ]);
        });

        $this->postJson('/api/v5/entreprise/ai/chat', [
            'messages' => [['role' => 'user', 'content' => 'Bonjour']],
        ])->assertForbidden()
            ->assertJsonPath('error', 'PLAN_AI_QUOTA_REACHED')
            ->assertJsonPath('limite', 300);

        DB::table('ai_usages')
            ->where('entreprise_id', $entreprise->id)
            ->where('periode', $periode)
            ->update(['messages' => 299]);

        $this->postJson('/api/v5/entreprise/ai/chat', [
            'messages' => [['role' => 'user', 'content' => 'Bonjour']],
        ])->assertOk();

        $this->assertDatabaseHas('ai_usages', [
            'entreprise_id' => $entreprise->id,
            'periode' => $periode,
            'messages' => 300,
        ]);
    }

    public function test_le_sync_et_l_export_filtrent_les_donnees_comptables_en_pro(): void
    {
        [$entreprise, $admin] = $this->creerEntrepriseAvecAdmin('pro', 'pro-sync');
        CategorieDepense::create([
            'entreprise_id' => $entreprise->id,
            'nom' => 'Loyer',
            'actif' => true,
        ]);
        CompteTresorerie::creerComptesParDefaut($entreprise->id);
        $compte = CompteTresorerie::where('entreprise_id', $entreprise->id)->firstOrFail();
        MouvementTresorerie::create([
            'entreprise_id' => $entreprise->id,
            'compte_tresorerie_id' => $compte->id,
            'date_mouvement' => now()->toDateString(),
            'sens' => 'entree',
            'montant' => 5000,
            'libelle' => 'Encaissement',
            'type_operation' => 'vente',
            'user_id' => $admin->id,
        ]);
        Sanctum::actingAs($admin);

        $status = $this->getJson('/api/v5/entreprise/sync-status')->assertOk()->json('data');
        $this->assertArrayNotHasKey('categories_depense', $status);
        $this->assertArrayHasKey('comptes_tresorerie', $status);
        $this->assertArrayHasKey('mouvements_tresorerie', $status);

        $export = $this->getJson('/api/v5/entreprise/export-complet')->assertOk()->json('data');
        $this->assertSame([], $export['categories_depense']);
        $this->assertSame([], $export['depenses']);
        $this->assertNotEmpty($export['comptes_tresorerie']);
        $this->assertNotEmpty($export['mouvements_tresorerie']);
        $this->assertSame([], $export['declarations_tva']);
    }

    public function test_le_superadmin_configure_les_tarifs_et_limites_des_plans(): void
    {
        $super = SuperAdmin::create([
            'nom' => 'Super Admin',
            'email' => 'super-plans@example.test',
            'password' => 'superpass123',
            'actif' => true,
        ]);
        $token = $super->createToken('superadmin_token')->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}"];

        $this->withHeaders($headers)
            ->getJson('/api/v5/superadmin/plans')
            ->assertOk()
            ->assertJsonPath('data.plans.pro.prix.1_mois', 10000)
            ->assertJsonPath('data.plans.pro.limites.entrepots', 3)
            ->assertJsonPath('data.plans.business.limites.entrepots', null)
            ->assertJsonPath('data.essai_jours', 14);

        $this->withHeaders($headers)
            ->putJson('/api/v5/superadmin/plans/pro', [
                'prix_1_mois' => 12000,
                'prix_6_mois' => 60000,
                'prix_12_mois' => 100000,
                'entrepots' => 5,
                'utilisateurs' => 8,
            ])
            ->assertOk()
            ->assertJsonPath('data.prix.1_mois', 12000)
            ->assertJsonPath('data.limites.entrepots', 5)
            ->assertJsonPath('data.limites.utilisateurs', 8);

        $this->assertDatabaseHas('parametres_plans', [
            'plan' => 'pro',
            'prix_1_mois' => 12000,
            'entrepots' => 5,
            'utilisateurs' => 8,
        ]);

        $this->withHeaders($headers)
            ->putJson('/api/v5/superadmin/plans/business', [
                'entrepots' => null,
                'utilisateurs' => 25,
                'prix_12_mois' => 250000,
            ])
            ->assertOk()
            ->assertJsonPath('data.limites.entrepots', null)
            ->assertJsonPath('data.limites.utilisateurs', 25);

        $plans = app(PlanService::class);
        $this->assertSame(['1_mois' => 12000, '6_mois' => 60000, '12_mois' => 100000], $plans->prix('pro'));
        $this->assertSame(['entrepots' => 5, 'utilisateurs' => 8, 'messages_ia_mois' => 0], $plans->limites('pro'));

        [$entreprise, $admin] = $this->creerEntrepriseAvecAdmin('pro', 'config-pro');
        Sanctum::actingAs($admin);

        foreach (['Un', 'Deux', 'Trois', 'Quatre', 'Cinq'] as $nom) {
            $this->postJson('/api/v5/entreprise/entrepots', ['nom' => $nom, 'actif' => true])
                ->assertCreated();
        }
        $this->postJson('/api/v5/entreprise/entrepots', ['nom' => 'Six', 'actif' => true])
            ->assertForbidden()
            ->assertJsonPath('limite', 5);
    }

    public function test_la_duree_d_essai_configuree_est_appliquee_aux_nouvelles_licences(): void
    {
        ParametrePlan::where('plan', 'essai')->update(['essai_jours' => 21]);
        $plans = app(PlanService::class);
        $this->assertSame(21, $plans->essaiJours());

        $entreprise = Entreprise::create([
            'nom' => 'Entreprise essai duree',
            'email' => 'essai-duree@example.test',
            'actif' => true,
        ]);
        $licence = app(LicenceService::class)->creerEssai($entreprise);
        $jours = (int) round(now()->diffInDays($licence->date_expiration));

        $this->assertSame(21, $jours);
    }

    public function test_l_endpoint_plans_entreprise_est_reserve_aux_utilisateurs_authentifies(): void
    {
        [$entreprise, $admin] = $this->creerEntrepriseAvecAdmin('pro', 'plans-publics');
        Sanctum::actingAs($admin);

        $this->getJson('/api/v5/entreprise/plans')
            ->assertOk()
            ->assertJsonPath('data.plans.pro.fonctionnalites.tresorerie', true)
            ->assertJsonPath('data.plans.pro.fonctionnalites.comptabilite', false)
            ->assertJsonPath('data.plans.pro.prix.6_mois', 55000)
            ->assertJsonPath('data.plans.pro.prix.12_mois', 95000)
            ->assertJsonPath('data.plans.business.prix.12_mois', 200000)
            ->assertJsonPath('data.essai_jours', 14);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v5/entreprise/plans')->assertUnauthorized();

        $this->getJson('/api/v5/entreprise/plans-publics')
            ->assertOk()
            ->assertJsonPath('data.essai_jours', 14)
            ->assertJsonPath('data.plans.pro.prix.1_mois', 10000);
    }

    public function test_un_utilisateur_d_entreprise_ne_peut_pas_modifier_les_plans(): void
    {
        [, $admin] = $this->creerEntrepriseAvecAdmin('business', 'plans-interdits');
        Sanctum::actingAs($admin);

        $this->putJson('/api/v5/superadmin/plans/pro', ['prix_1_mois' => 1])
            ->assertUnauthorized();

        $this->getJson('/api/v5/superadmin/plans')->assertUnauthorized();
    }

    public function test_la_configuration_des_plans_refuse_les_valeurs_invalides(): void
    {
        $super = SuperAdmin::create([
            'nom' => 'Super Admin',
            'email' => 'super-validation@example.test',
            'password' => 'superpass123',
            'actif' => true,
        ]);
        $token = $super->createToken('superadmin_token')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson('/api/v5/superadmin/plans/pro', [
                'prix_1_mois' => -5,
                'entrepots' => 0,
                'essai_jours' => 0,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['prix_1_mois', 'entrepots', 'essai_jours']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson('/api/v5/superadmin/plans/inconnu', ['prix_1_mois' => 1000])
            ->assertNotFound();
    }
}
