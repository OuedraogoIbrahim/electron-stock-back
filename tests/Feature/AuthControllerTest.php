<?php

namespace Tests\Feature;

use App\Models\Configuration;
use App\Models\Entreprise;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthControllerTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $entreprise;
    private Role $role;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entreprise = Entreprise::create([
            'nom' => 'Entreprise Test',
            'actif' => true,
        ]);

        Configuration::create([
            'entreprise_id' => $this->entreprise->id,
        ]);

        $this->role = Role::create([
            'nom' => 'Admin',
            'slug' => 'admin',
            'est_systeme' => true,
        ]);

        $this->user = User::create([
            'entreprise_id' => $this->entreprise->id,
            'role_id' => $this->role->id,
            'nom' => 'Dupont',
            'prenom' => 'Jean',
            'email' => 'jean@test.com',
            'password' => bcrypt('secret123'),
            'actif' => true,
        ]);
    }

    public function test_login_with_valid_credentials_returns_token(): void
    {
        $response = $this->postJson('/api/v5/entreprise/login', [
            'identifiant' => 'jean@test.com',
            'password' => 'secret123',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'token',
                    'user' => ['id', 'nom', 'email'],
                ],
            ]);
    }

    public function test_login_with_inactive_user_returns_403(): void
    {
        $this->user->update(['actif' => false]);

        $response = $this->postJson('/api/v5/entreprise/login', [
            'identifiant' => 'jean@test.com',
            'password' => 'secret123',
        ]);

        $response->assertStatus(403);
    }

    public function test_me_returns_authenticated_user_profile(): void
    {
        $token = $this->user->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v5/entreprise/me');

        $response->assertStatus(200)
            ->assertJsonPath('data.email', 'jean@test.com');
    }

    public function test_logout_revokes_current_token(): void
    {
        $token = $this->user->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v5/entreprise/logout');

        $response->assertStatus(200);
        $this->assertCount(0, $this->user->fresh()->tokens);
    }
}
