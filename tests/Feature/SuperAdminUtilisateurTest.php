<?php

namespace Tests\Feature;

use App\Models\Configuration;
use App\Models\Entreprise;
use App\Models\Role;
use App\Models\SuperAdmin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SuperAdminUtilisateurTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): SuperAdmin
    {
        return SuperAdmin::firstOrCreate(
            ['email' => 'super-users@example.test'],
            [
                'nom' => 'Super Admin',
                'password' => 'superpass123',
                'actif' => true,
            ],
        );
    }

    private function entrepriseAvecUtilisateurs(string $suffixe): array
    {
        $entreprise = Entreprise::create([
            'nom' => 'Entreprise '.$suffixe,
            'email' => $suffixe.'@example.test',
            'actif' => true,
        ]);
        Configuration::create(['entreprise_id' => $entreprise->id]);

        $role = Role::create([
            'entreprise_id' => $entreprise->id,
            'nom' => 'Vendeur',
            'slug' => 'vendeur',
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

        $vendeur = User::create([
            'entreprise_id' => $entreprise->id,
            'role_id' => $role->id,
            'nom' => 'Vendeur',
            'prenom' => 'Test',
            'email' => $suffixe.'-vendeur@example.test',
            'password' => 'secret123',
            'actif' => true,
        ]);

        return [$entreprise, $admin, $vendeur];
    }

    private function entetesSuperAdmin(): array
    {
        $token = $this->superAdmin()->createToken('superadmin_token')->plainTextToken;

        return ['Authorization' => "Bearer {$token}"];
    }

    public function test_le_superadmin_liste_les_utilisateurs_d_une_entreprise_sans_mot_de_passe(): void
    {
        [$entreprise, $admin, $vendeur] = $this->entrepriseAvecUtilisateurs('liste');
        [$autreEntreprise] = $this->entrepriseAvecUtilisateurs('autre');

        $response = $this->withHeaders($this->entetesSuperAdmin())
            ->getJson("/api/v5/superadmin/entreprises/{$entreprise->id}/utilisateurs")
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($admin->id, $ids);
        $this->assertContains($vendeur->id, $ids);
        $this->assertNotContains($autreEntreprise->users()->first()?->id, $ids);

        $premier = $response->json('data.0');
        $this->assertArrayHasKey('role', $premier);
        $this->assertArrayNotHasKey('password', $premier);
        $this->assertStringNotContainsString('password', $response->getContent());
    }

    public function test_le_reset_retourne_un_mot_de_passe_une_seule_fois_et_revoque_les_jetons(): void
    {
        [$entreprise, $admin, $vendeur] = $this->entrepriseAvecUtilisateurs('reset');
        $ancienJeton = $vendeur->createToken('access_token')->plainTextToken;
        $admin->createToken('access_token');

        $response = $this->withHeaders($this->entetesSuperAdmin())
            ->postJson("/api/v5/superadmin/entreprises/{$entreprise->id}/utilisateurs/{$vendeur->id}/reset-password")
            ->assertOk()
            ->assertJsonPath('data.expire_apres_copie', true)
            ->assertJsonPath('data.utilisateur.id', $vendeur->id);

        $motDePasse = $response->json('data.mot_de_passe_temporaire');
        $this->assertIsString($motDePasse);
        $this->assertGreaterThanOrEqual(18, strlen($motDePasse));
        $this->assertNotSame('secret123', $motDePasse);

        // L'ancien mot de passe ne fonctionne plus et les sessions sont révoquées.
        $this->assertFalse(Hash::check('secret123', $vendeur->fresh()->password));
        $this->assertTrue(Hash::check($motDePasse, $vendeur->fresh()->password));
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $vendeur->id,
            'tokenable_type' => User::class,
        ]);
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $admin->id,
            'tokenable_type' => User::class,
        ]);

        // La liste ne réexpose jamais le mot de passe.
        $liste = $this->withHeaders($this->entetesSuperAdmin())
            ->getJson("/api/v5/superadmin/entreprises/{$entreprise->id}/utilisateurs")
            ->assertOk();
        $this->assertStringNotContainsString($motDePasse, $liste->getContent());

        // Le mot de passe temporaire permet bien de se connecter.
        $this->postJson('/api/v5/entreprise/login', [
            'identifiant' => $vendeur->email,
            'password' => $motDePasse,
        ])->assertOk();
    }

    public function test_le_reset_refuse_un_utilisateur_d_une_autre_entreprise(): void
    {
        [$entreprise] = $this->entrepriseAvecUtilisateurs('cible');
        [, , $vendeurAutre] = $this->entrepriseAvecUtilisateurs('etrangere');

        $this->withHeaders($this->entetesSuperAdmin())
            ->postJson("/api/v5/superadmin/entreprises/{$entreprise->id}/utilisateurs/{$vendeurAutre->id}/reset-password")
            ->assertNotFound()
            ->assertJsonPath('error', 'UTILISATEUR_INTROUVABLE');

        $this->assertTrue(Hash::check('secret123', $vendeurAutre->fresh()->password));
    }

    public function test_un_utilisateur_d_entreprise_ne_peut_pas_lister_ni_reset_les_comptes(): void
    {
        [$entreprise, $admin, $vendeur] = $this->entrepriseAvecUtilisateurs('interdit');
        $token = $admin->createToken('access_token')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/v5/superadmin/entreprises/{$entreprise->id}/utilisateurs")
            ->assertUnauthorized();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v5/superadmin/entreprises/{$entreprise->id}/utilisateurs/{$vendeur->id}/reset-password")
            ->assertUnauthorized();
    }
}
