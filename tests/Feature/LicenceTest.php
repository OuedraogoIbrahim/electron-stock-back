<?php

namespace Tests\Feature;

use App\Models\ActivationLicence;
use App\Models\Configuration;
use App\Models\Entreprise;
use App\Models\Licence;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SuperAdmin;
use App\Models\User;
use App\Services\LicenceService;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LicenceTest extends TestCase
{
    use RefreshDatabase;

    private function entrepriseAvecAdmin(string $suffixe = 'a'): array
    {
        $entreprise = Entreprise::create([
            'nom' => 'Entreprise '.$suffixe,
            'email' => $suffixe.'@example.test',
            'actif' => true,
        ]);

        Configuration::create(['entreprise_id' => $entreprise->id]);

        $role = Role::create([
            'entreprise_id' => $entreprise->id,
            'nom' => 'Administrateur',
            'slug' => 'admin',
            'est_systeme' => true,
        ]);

        $user = User::create([
            'entreprise_id' => $entreprise->id,
            'role_id' => $role->id,
            'nom' => 'Admin',
            'email' => $suffixe.'-admin@example.test',
            'password' => 'secret123',
            'actif' => true,
        ]);

        return [$entreprise, $user];
    }

    private function superAdmin(): SuperAdmin
    {
        return SuperAdmin::create([
            'nom' => 'Super Admin',
            'email' => 'super@example.test',
            'password' => 'superpass123',
            'actif' => true,
        ]);
    }

    private function cleDeTest(): void
    {
        if (! config('licence.private_key') || ! config('licence.public_key')) {
            $paire = sodium_crypto_sign_keypair();
            config([
                'licence.private_key' => base64_encode(sodium_crypto_sign_secretkey($paire)),
                'licence.public_key' => base64_encode(sodium_crypto_sign_publickey($paire)),
            ]);
        }
    }

    public function test_register_cree_une_licence_d_essai_active(): void
    {
        Permission::create([
            'code' => 'exercice.view',
            'nom' => 'Consulter les exercices comptables',
            'module' => 'finance',
        ]);

        $response = $this->postJson('/api/v5/entreprise/register', [
            'entreprise_nom' => 'Nouvelle Entreprise',
            'nom' => 'Admin',
            'email' => 'nouveau@example.test',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertCreated();

        $entrepriseId = $response->json('data.entreprise.id');
        $licence = Licence::where('entreprise_id', $entrepriseId)->first();

        $this->assertNotNull($licence);
        $this->assertSame('active', $licence->statutEffectif());
        $this->assertTrue($licence->date_expiration->greaterThan(now()->addDays(13)));
    }

    public function test_les_routes_metier_sont_bloquees_sans_licence_et_autorisees_avec(): void
    {
        [$entreprise, $user] = $this->entrepriseAvecAdmin();
        Sanctum::actingAs($user);

        $this->getJson('/api/v5/entreprise/configuration')
            ->assertForbidden()
            ->assertJsonPath('error', 'LICENCE_ABSENTE');

        $this->activerLicence($entreprise->id);

        $this->getJson('/api/v5/entreprise/configuration')->assertOk();
    }

    public function test_une_licence_expiree_bloque_les_routes_metier(): void
    {
        [$entreprise, $user] = $this->entrepriseAvecAdmin();
        Sanctum::actingAs($user);
        $this->activerLicence($entreprise->id, now()->subMinute());

        $this->getJson('/api/v5/entreprise/configuration')
            ->assertForbidden()
            ->assertJsonPath('error', 'LICENCE_EXPIREE');
    }

    public function test_une_licence_revoquee_bloque_les_routes_metier(): void
    {
        [$entreprise, $user] = $this->entrepriseAvecAdmin();
        Sanctum::actingAs($user);
        $licence = $this->activerLicence($entreprise->id);
        $licence->update(['statut' => Licence::STATUT_REVOQUEE, 'revoquee_at' => now()]);

        $this->getJson('/api/v5/entreprise/configuration')
            ->assertForbidden()
            ->assertJsonPath('error', 'LICENCE_REVOQUEE');
    }

    public function test_la_route_de_verification_reste_accessible_meme_si_licence_expiree(): void
    {
        $this->cleDeTest();
        [$entreprise, $user] = $this->entrepriseAvecAdmin();
        Sanctum::actingAs($user);
        $this->activerLicence($entreprise->id, now()->subDay());

        $response = $this->postJson('/api/v5/entreprise/licence/verifier', [
            'machine_id' => 'machine-001',
            'nom_machine' => 'Poste caisse',
            'version_app' => '1.0.0',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.licence.statut', 'expiree')
            ->assertJsonPath('data.licence.valide', false)
            ->assertJsonStructure(['data' => ['licence', 'jeton', 'server_time', 'verification_max_heures']]);

        $this->assertDatabaseHas('activations_licence', [
            'entreprise_id' => $entreprise->id,
            'machine_id' => 'machine-001',
            'nom_machine' => 'Poste caisse',
        ]);

        $licence = Licence::where('entreprise_id', $entreprise->id)->first();
        $this->assertNotNull($licence->derniere_verification_at);

        // Le jeton signé est vérifiable avec la clé publique.
        $payload = app(LicenceService::class)->verifierJeton($response->json('data.jeton'));
        $this->assertNotNull($payload);
        $this->assertSame('expiree', $payload['statut']);
        $this->assertSame($entreprise->id, $payload['entreprise_id']);
    }

    public function test_le_superadmin_peut_lister_les_entreprises_creer_renouveler_et_revoquer(): void
    {
        [$entreprise, $user] = $this->entrepriseAvecAdmin();
        $this->activerLicence($entreprise->id, now()->subDay());
        $super = $this->superAdmin();
        $token = $super->createToken('superadmin_token')->plainTextToken;

        $headers = ['Authorization' => "Bearer {$token}"];

        $this->withHeaders($headers)
            ->getJson('/api/v5/superadmin/entreprises')
            ->assertOk()
            ->assertJsonPath('data.0.id', $entreprise->id)
            ->assertJsonPath('data.0.licence_statut', 'expiree')
            ->assertJsonPath('stats.total', 1)
            ->assertJsonPath('stats.expirees', 1);

        $expiration = now()->addMonths(6)->startOfDay()->toIso8601String();

        $this->withHeaders($headers)
            ->postJson("/api/v5/superadmin/entreprises/{$entreprise->id}/licence", [
                'date_expiration' => $expiration,
                'plan' => 'pro',
            ])
            ->assertOk()
            ->assertJsonPath('data.statut', 'active')
            ->assertJsonPath('data.plan', 'pro');

        $this->assertDatabaseHas('licences', [
            'entreprise_id' => $entreprise->id,
            'statut' => 'active',
            'plan' => 'pro',
        ]);

        $this->withHeaders($headers)
            ->deleteJson("/api/v5/superadmin/entreprises/{$entreprise->id}/licence", [
                'motif' => 'Impayé',
            ])
            ->assertOk()
            ->assertJsonPath('data.statut', 'revoquee')
            ->assertJsonPath('data.motif_revocation', 'Impayé');

        $this->assertDatabaseHas('licences', [
            'entreprise_id' => $entreprise->id,
            'statut' => Licence::STATUT_REVOQUEE,
            'motif_revocation' => 'Impayé',
        ]);
    }

    public function test_le_superadmin_cree_une_licence_pour_une_entreprise_sans_licence(): void
    {
        [$entreprise] = $this->entrepriseAvecAdmin('sans');
        $super = $this->superAdmin();
        $token = $super->createToken('superadmin_token')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v5/superadmin/entreprises/{$entreprise->id}/licence", [
            'date_expiration' => now()->addYear()->toIso8601String(),
        ])->assertOk()
            ->assertJsonPath('data.statut', 'active')
            ->assertJsonPath('data.entreprise_id', $entreprise->id);

        $this->assertDatabaseHas('licences', [
            'entreprise_id' => $entreprise->id,
            'reference' => sprintf('LIC-%s-%05d', now()->format('Y'), $entreprise->id),
        ]);
    }

    public function test_le_superadmin_refuse_une_date_d_expiration_passee(): void
    {
        [$entreprise] = $this->entrepriseAvecAdmin('passe');
        $super = $this->superAdmin();
        $token = $super->createToken('superadmin_token')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v5/superadmin/entreprises/{$entreprise->id}/licence", [
            'date_expiration' => now()->subDay()->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('date_expiration');
    }

    public function test_le_superadmin_ne_depend_pas_d_une_licence_d_entreprise(): void
    {
        $super = $this->superAdmin();
        $token = $super->createToken('superadmin_token')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v5/superadmin/entreprises')->assertOk();
        // Les routes métier d'entreprise restent fermées au superadmin (pas d'entreprise).
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v5/entreprise/dashboard/stats')->assertForbidden();
    }

    public function test_un_utilisateur_d_entreprise_ne_peut_pas_acceder_aux_routes_superadmin(): void
    {
        [$entreprise, $user] = $this->entrepriseAvecAdmin();
        $this->activerLicence($entreprise->id);
        $token = $user->createToken('access_token')->plainTextToken;

        // La route superadmin n'accepte que le guard superadmin ; le jeton d'un
        // utilisateur d'entreprise est rejeté à l'authentification (401).
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v5/superadmin/entreprises')
            ->assertUnauthorized();
    }

    public function test_la_verification_met_a_jour_la_derniere_verification_et_la_derniere_connexion_du_poste(): void
    {
        $this->cleDeTest();
        $this->travelTo(Carbon::parse('2026-12-18 08:00:00'));
        [$entreprise, $user] = $this->entrepriseAvecAdmin();
        Sanctum::actingAs($user);
        $this->activerLicence($entreprise->id, Carbon::parse('2027-01-01 00:00:00'));

        $this->postJson('/api/v5/entreprise/licence/verifier', [
            'machine_id' => 'm1',
            'nom_machine' => 'Caisse 1',
            'version_app' => '1.0.0',
        ])->assertOk()->assertJsonPath('data.licence.valide', true);

        $activation = ActivationLicence::where('machine_id', 'm1')->first();
        $this->assertNotNull($activation);
        $this->assertTrue($activation->derniere_connexion_at->equalTo(Carbon::parse('2026-12-18 08:00:00')));

        $licence = Licence::where('entreprise_id', $entreprise->id)->first();
        $this->assertTrue($licence->derniere_verification_at->equalTo(Carbon::parse('2026-12-18 08:00:00')));
    }

    public function test_endpoint_licence_retourne_les_donnees_sans_ecrire(): void
    {
        $this->cleDeTest();
        [$entreprise, $user] = $this->entrepriseAvecAdmin();
        Sanctum::actingAs($user);
        $licence = $this->activerLicence($entreprise->id);

        $this->getJson('/api/v5/entreprise/licence')
            ->assertOk()
            ->assertJsonPath('data.licence.reference', $licence->reference)
            ->assertJsonPath('data.licence.statut', 'active')
            ->assertJsonPath('data.verification_max_heures', 48);

        $this->assertNull($licence->fresh()->derniere_verification_at);
    }

    public function test_le_superadmin_est_cree_par_le_seeder_uniquement(): void
    {
        config([
            'licence.superadmin.nom' => 'Super Seed',
            'licence.superadmin.email' => 'seed@example.test',
            'licence.superadmin.password' => 'seedpass123',
        ]);

        $this->seed(SuperAdminSeeder::class);
        $this->seed(SuperAdminSeeder::class); // idempotent

        $this->assertSame(1, SuperAdmin::count());
        $this->assertDatabaseHas('super_admins', [
            'email' => 'seed@example.test',
            'nom' => 'Super Seed',
            'actif' => true,
        ]);

        $this->postJson('/api/v5/superadmin/login', [
            'email' => 'seed@example.test',
            'password' => 'seedpass123',
        ])->assertOk()->assertJsonStructure(['data' => ['admin', 'token']]);
    }

    public function test_aucune_route_ne_permet_de_creer_un_superadmin(): void
    {
        $payload = [
            'nom' => 'Intrus',
            'email' => 'intrus@example.test',
            'password' => 'superpass123',
            'password_confirmation' => 'superpass123',
        ];

        $this->postJson('/api/v5/superadmin/setup', $payload)->assertNotFound();
        $this->getJson('/api/v5/superadmin/etat')->assertNotFound();
        $this->assertDatabaseMissing('super_admins', ['email' => 'intrus@example.test']);
    }

    public function test_login_superadmin_retourne_un_jeton_et_refuse_mauvais_mot_de_passe(): void
    {
        $this->superAdmin();

        $this->postJson('/api/v5/superadmin/login', [
            'email' => 'super@example.test',
            'password' => 'mauvais',
        ])->assertUnauthorized();

        $response = $this->postJson('/api/v5/superadmin/login', [
            'email' => 'super@example.test',
            'password' => 'superpass123',
        ]);

        $response->assertOk()->assertJsonStructure(['data' => ['admin', 'token']]);

        $token = $response->json('data.token');
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v5/superadmin/me')
            ->assertOk()
            ->assertJsonPath('data.email', 'super@example.test');
    }
}
