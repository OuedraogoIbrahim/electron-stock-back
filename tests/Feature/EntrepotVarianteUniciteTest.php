<?php

namespace Tests\Feature;

use App\Models\CategorieProduit;
use App\Models\Entrepot;
use App\Models\Entreprise;
use App\Models\Permission;
use App\Models\Produit;
use App\Models\Role;
use App\Models\User;
use App\Models\VarianteProduit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EntrepotVarianteUniciteTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $entreprise;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entreprise = Entreprise::create([
            'nom' => 'Entreprise Unicite',
            'actif' => true,
        ]);
        $this->activerLicence($this->entreprise->id);

        $role = Role::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Gestionnaire',
            'slug' => 'gestionnaire-unicite',
            'est_systeme' => false,
        ]);

        $permissions = [
            Permission::create([
                'code' => 'entrepot.manage',
                'nom' => 'Gerer les entrepots',
                'module' => 'entrepot',
            ]),
            Permission::create([
                'code' => 'produit.manage',
                'nom' => 'Gerer les produits',
                'module' => 'produit',
            ]),
        ];
        $role->permissions()->sync(array_map(
            fn (Permission $permission) => $permission->id,
            $permissions,
        ));

        $this->user = User::create([
            'entreprise_id' => $this->entreprise->id,
            'role_id' => $role->id,
            'nom' => 'Ouedraogo',
            'prenom' => 'Awa',
            'email' => 'unicite@example.test',
            'password' => bcrypt('secret123'),
            'actif' => true,
        ]);

        $this->actingAs($this->user);
    }

    public function test_entrepot_name_is_unique_regardless_of_case_or_outer_spaces(): void
    {
        $this->postJson('/api/v5/entreprise/entrepots', [
            'nom' => 'Magasin',
            'actif' => false,
        ])->assertCreated();

        $this->postJson('/api/v5/entreprise/entrepots', [
            'nom' => '  mAgAsIn  ',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('nom');

        $this->assertDatabaseCount('entrepots', 1);
    }

    public function test_entrepot_update_rejects_another_name_but_accepts_its_own(): void
    {
        $magasin = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Magasin',
            'actif' => true,
        ]);
        Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Depot Centre',
            'actif' => true,
        ]);

        $this->putJson("/api/v5/entreprise/entrepots/{$magasin->id}", [
            'nom' => '  depot centre  ',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('nom');

        $this->putJson("/api/v5/entreprise/entrepots/{$magasin->id}", [
            'nom' => '  magasin  ',
        ])->assertOk()
            ->assertJsonPath('data.nom', 'magasin');
    }

    public function test_entrepot_replay_with_same_local_id_stays_idempotent(): void
    {
        $payload = [
            'id_local' => 'local_magasin',
            'nom' => 'Magasin',
        ];

        $this->postJson('/api/v5/entreprise/entrepots', $payload)
            ->assertCreated();

        $this->postJson('/api/v5/entreprise/entrepots', $payload)
            ->assertOk()
            ->assertJsonPath('idempotent', true);

        $this->assertDatabaseCount('entrepots', 1);
    }

    public function test_variant_name_is_unique_per_product_and_can_repeat_on_another_product(): void
    {
        $produitA = $this->creerProduit('T-shirt');
        $produitB = $this->creerProduit('Polo');

        $this->postJson("/api/v5/entreprise/produits/{$produitA->id}/variantes", [
            'nom' => 'Rouge',
            'actif' => false,
        ])->assertCreated();

        $this->postJson("/api/v5/entreprise/produits/{$produitA->id}/variantes", [
            'nom' => '  rouge  ',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('nom');

        $this->postJson("/api/v5/entreprise/produits/{$produitB->id}/variantes", [
            'nom' => 'Rouge',
        ])->assertCreated();

        $this->assertDatabaseCount('variantes_produits', 2);
    }

    public function test_variant_update_rejects_another_name_but_accepts_its_own(): void
    {
        $produit = $this->creerProduit('T-shirt');
        $rouge = VarianteProduit::create([
            'produit_id' => $produit->id,
            'nom' => 'Rouge',
            'actif' => true,
        ]);
        VarianteProduit::create([
            'produit_id' => $produit->id,
            'nom' => 'Bleu',
            'actif' => false,
        ]);

        $this->putJson(
            "/api/v5/entreprise/produits/{$produit->id}/variantes/{$rouge->id}",
            ['nom' => '  bleu  '],
        )->assertUnprocessable()
            ->assertJsonValidationErrors('nom');

        $this->putJson(
            "/api/v5/entreprise/produits/{$produit->id}/variantes/{$rouge->id}",
            ['nom' => '  rouge  '],
        )->assertOk()
            ->assertJsonPath('data.nom', 'rouge');
    }

    public function test_variant_replay_with_same_local_id_stays_idempotent(): void
    {
        $produit = $this->creerProduit('T-shirt');
        $payload = [
            'id_local' => 'local_variante_rouge',
            'nom' => 'Rouge',
        ];

        $this->postJson("/api/v5/entreprise/produits/{$produit->id}/variantes", $payload)
            ->assertCreated();

        $this->postJson("/api/v5/entreprise/produits/{$produit->id}/variantes", $payload)
            ->assertOk()
            ->assertJsonPath('idempotent', true);

        $this->assertDatabaseCount('variantes_produits', 1);
    }

    private function creerProduit(string $nom): Produit
    {
        $categorie = CategorieProduit::firstOrCreate(
            [
                'entreprise_id' => $this->entreprise->id,
                'nom' => 'Boissons',
            ],
            [
                'description' => null,
                'actif' => true,
            ],
        );

        return Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => $nom,
            'unite_mesure' => 'piece',
            'prix_achat' => 500,
            'prix_vente' => 750,
            'a_variantes' => true,
            'actif' => true,
        ]);
    }
}
