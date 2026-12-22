<?php

namespace Tests\Feature;

use App\Models\Entreprise;
use App\Models\CategorieDepense;
use App\Models\CategorieProduit;
use App\Models\Client;
use App\Models\CompteTresorerie;
use App\Models\DeclarationTva;
use App\Models\Devis;
use App\Models\Entrepot;
use App\Models\ExerciceComptable;
use App\Models\Facture;
use App\Models\Fournisseur;
use App\Models\Immobilisation;
use App\Models\Inventaire;
use App\Models\LigneVente;
use App\Models\Permission;
use App\Models\Produit;
use App\Models\ReceptionFournisseur;
use App\Models\Role;
use App\Models\SessionCaisse;
use App\Models\User;
use App\Models\Vente;
use App\Models\VarianteProduit;
use App\Services\AiChatService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

class AiChatSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $entreprise;
    private Role $role;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entreprise = Entreprise::create([
            'nom' => 'Entreprise IA',
            'actif' => true,
        ]);
        $this->activerLicence($this->entreprise->id);

        $this->role = Role::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Utilisateur',
            'slug' => 'utilisateur',
            'est_systeme' => false,
        ]);

        $this->user = User::create([
            'entreprise_id' => $this->entreprise->id,
            'role_id' => $this->role->id,
            'nom' => 'Diallo',
            'prenom' => 'Awa',
            'email' => 'awa@example.test',
            'password' => bcrypt('secret123'),
            'actif' => true,
        ]);
    }

    private function autoriser(string ...$codes): void
    {
        $ids = [];
        foreach ($codes as $code) {
            $ids[] = Permission::firstOrCreate(
                ['code' => $code],
                ['nom' => $code, 'module' => 'test'],
            )->id;
        }

        $this->role->permissions()->syncWithoutDetaching($ids);
    }

    public function test_chat_requires_the_ai_chat_permission(): void
    {
        $this->actingAs($this->user);

        $this->postJson('/api/v5/entreprise/ai/chat', [
            'messages' => [
                ['role' => 'user', 'content' => 'Bonjour'],
            ],
        ])->assertForbidden();
    }

    public function test_chat_allows_a_user_with_the_ai_chat_permission(): void
    {
        $permission = Permission::create([
            'code' => 'ai.chat',
            'nom' => 'Accès à l’assistant IA',
            'module' => 'ia',
        ]);
        $this->role->permissions()->sync([$permission->id]);

        $this->mock(AiChatService::class, function ($mock) {
            $mock->shouldReceive('chat')->once()->andReturn([
                'reply' => 'Bonjour',
                'actions' => [],
            ]);
        });

        $this->actingAs($this->user);

        $this->postJson('/api/v5/entreprise/ai/chat', [
            'messages' => [
                ['role' => 'user', 'content' => 'Bonjour'],
            ],
        ])->assertOk()
            ->assertJsonPath('reply', 'Bonjour')
            ->assertJsonPath('actions', []);
    }

    public function test_a_tool_requires_its_business_permission_even_with_chat_access(): void
    {
        $aiChat = Permission::create([
            'code' => 'ai.chat',
            'nom' => 'Accès à l’assistant IA',
            'module' => 'ia',
        ]);
        $this->role->permissions()->sync([$aiChat->id]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $result = $dispatch->invoke(
            $service,
            'creer_depense',
            [],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertFalse($result['succes']);
        $this->assertStringContainsString('depense.manage', $result['erreur']);
    }

    public function test_category_and_product_creation_tools_produce_ui_actions(): void
    {
        $permissions = [
            Permission::create([
                'code' => 'produit.manage',
                'nom' => 'Gérer les catégories de produits',
                'module' => 'produit',
            ]),
            Permission::create([
                'code' => 'produit.create',
                'nom' => 'Créer un produit',
                'module' => 'produit',
            ]),
        ];
        $this->role->permissions()->sync(array_map(fn (Permission $permission) => $permission->id, $permissions));

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $categorie = $dispatch->invoke(
            $service,
            'preparer_creation_categorie',
            ['nom' => 'Boissons', 'description' => 'Boissons fraîches'],
            $this->entreprise->id,
            $this->user,
        );
        $produit = $dispatch->invoke(
            $service,
            'preparer_creation_produit',
            [
                'nom' => 'Jus d’orange',
                'categorie_nom' => 'Boissons',
                'prix_achat' => 500,
                'prix_vente' => 750,
            ],
            $this->entreprise->id,
            $this->user,
        );

        $actions = (new ReflectionProperty($service, 'actions'))->getValue($service);

        $this->assertTrue($categorie['succes']);
        $this->assertTrue($produit['succes']);
        $this->assertCount(2, $actions);
        $this->assertSame('creation_categorie', $actions[0]['type']);
        $this->assertSame('creation_produit', $actions[1]['type']);
        $this->assertSame('Boissons', $actions[1]['valeurs']['categorie_nom']);
    }

    public function test_existing_category_is_reused_instead_of_recreated(): void
    {
        $permissions = [
            Permission::create([
                'code' => 'produit.manage',
                'nom' => 'Gérer les catégories de produits',
                'module' => 'produit',
            ]),
            Permission::create([
                'code' => 'produit.create',
                'nom' => 'Créer un produit',
                'module' => 'produit',
            ]),
        ];
        $this->role->permissions()->sync(array_map(fn (Permission $permission) => $permission->id, $permissions));

        CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boissons',
            'description' => 'Boissons fraîches',
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $categorie = $dispatch->invoke(
            $service,
            'preparer_creation_categorie',
            ['nom' => 'boissons'],
            $this->entreprise->id,
            $this->user,
        );
        $produit = $dispatch->invoke(
            $service,
            'preparer_creation_produit',
            [
                'nom' => 'Jus d’orange 1 L',
                'categorie_nom' => 'boissons',
                'prix_achat' => 500,
                'prix_vente' => 750,
            ],
            $this->entreprise->id,
            $this->user,
        );

        $actions = (new ReflectionProperty($service, 'actions'))->getValue($service);

        $this->assertTrue($categorie['succes']);
        $this->assertTrue($categorie['categorie_existante']);
        $this->assertTrue($produit['succes']);
        $this->assertCount(1, $actions);
        $this->assertSame('creation_produit', $actions[0]['type']);
        $this->assertSame('Boissons', $actions[0]['valeurs']['categorie_nom']);
    }

    public function test_product_creation_requests_category_creation_only_when_missing(): void
    {
        Permission::create([
            'code' => 'produit.create',
            'nom' => 'Créer un produit',
            'module' => 'produit',
        ]);
        $this->role->permissions()->sync(Permission::where('code', 'produit.create')->pluck('id')->all());

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $resultat = $dispatch->invoke(
            $service,
            'preparer_creation_produit',
            [
                'nom' => 'Jus d’orange 1 L',
                'categorie_nom' => 'Boissons',
                'prix_achat' => 500,
                'prix_vente' => 750,
            ],
            $this->entreprise->id,
            $this->user,
        );

        $actions = (new ReflectionProperty($service, 'actions'))->getValue($service);

        $this->assertFalse($resultat['succes']);
        $this->assertTrue($resultat['categorie_manquante']);
        $this->assertCount(0, $actions);
    }

    public function test_client_crud_tools_produce_ui_actions_without_direct_write(): void
    {
        $permissions = [
            Permission::create([
                'code' => 'client.view',
                'nom' => 'Voir les clients',
                'module' => 'client',
            ]),
            Permission::create([
                'code' => 'client.manage',
                'nom' => 'Gérer les clients',
                'module' => 'client',
            ]),
        ];
        $this->role->permissions()->sync(array_map(fn (Permission $permission) => $permission->id, $permissions));

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $creation = $dispatch->invoke(
            $service,
            'creer_client',
            [
                'nom' => 'Aminata Ouédraogo',
                'telephone' => '+226 70 00 00 01',
                'email' => 'aminata@example.test',
                'adresse' => 'Ouagadougou',
                'limite_credit' => 50000,
            ],
            $this->entreprise->id,
            $this->user,
        );
        $ouverture = $dispatch->invoke(
            $service,
            'afficher_clients',
            ['recherche' => 'Aminata'],
            $this->entreprise->id,
            $this->user,
        );
        $modification = $dispatch->invoke(
            $service,
            'modifier_client',
            ['nom_actuel' => 'Aminata Ouédraogo', 'limite_credit' => 75000],
            $this->entreprise->id,
            $this->user,
        );
        $suppression = $dispatch->invoke(
            $service,
            'supprimer_client',
            ['telephone_actuel' => '+226 70 00 00 01'],
            $this->entreprise->id,
            $this->user,
        );

        $actions = (new ReflectionProperty($service, 'actions'))->getValue($service);

        $this->assertTrue($creation['succes']);
        $this->assertTrue($ouverture['succes']);
        $this->assertTrue($modification['succes']);
        $this->assertTrue($suppression['succes']);
        $this->assertCount(4, $actions);
        $this->assertSame('creation_client', $actions[0]['type']);
        $this->assertSame('ouverture_clients', $actions[1]['type']);
        $this->assertSame('modification_client', $actions[2]['type']);
        $this->assertSame('suppression_client', $actions[3]['type']);
        $this->assertSame('/sales/clients', $actions[0]['route']);
        $this->assertSame(75000.0, $actions[2]['valeurs']['limite_credit']);
        $this->assertSame('+226 70 00 00 01', $actions[3]['valeurs']['telephone_actuel']);
        $this->assertDatabaseCount('clients', 0);
    }

    public function test_client_creation_rejects_an_existing_phone_number(): void
    {
        Permission::create([
            'code' => 'client.manage',
            'nom' => 'Gérer les clients',
            'module' => 'client',
        ]);
        $this->role->permissions()->sync(Permission::where('code', 'client.manage')->pluck('id')->all());

        Client::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Client existant',
            'telephone' => '+226 70 00 00 01',
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $resultat = $dispatch->invoke(
            $service,
            'creer_client',
            [
                'nom' => 'Aminata Ouédraogo',
                'telephone' => '+226 70 00 00 01',
            ],
            $this->entreprise->id,
            $this->user,
        );

        $actions = (new ReflectionProperty($service, 'actions'))->getValue($service);

        $this->assertFalse($resultat['succes']);
        $this->assertCount(0, $actions);
    }

    public function test_category_and_product_crud_tools_produce_ui_actions(): void
    {
        $permissions = [
            Permission::create([
                'code' => 'produit.view',
                'nom' => 'Voir les produits',
                'module' => 'produit',
            ]),
            Permission::create([
                'code' => 'produit.manage',
                'nom' => 'Gérer les catégories de produits',
                'module' => 'produit',
            ]),
            Permission::create([
                'code' => 'produit.update',
                'nom' => 'Modifier un produit',
                'module' => 'produit',
            ]),
            Permission::create([
                'code' => 'produit.delete',
                'nom' => 'Supprimer un produit',
                'module' => 'produit',
            ]),
        ];
        $this->role->permissions()->sync(array_map(fn (Permission $permission) => $permission->id, $permissions));

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $appels = [
            ['afficher_categories', ['recherche' => 'Boi'], 'ouverture_categories'],
            ['modifier_categorie', ['nom_actuel' => 'Boissons', 'nom' => 'Boissons fraîches'], 'modification_categorie'],
            ['supprimer_categorie', ['nom_actuel' => 'Boissons fraîches'], 'suppression_categorie'],
            ['afficher_produits', ['recherche' => 'Jus'], 'ouverture_produits'],
            ['modifier_produit', ['nom_actuel' => 'Jus d’orange', 'prix_vente' => 900], 'modification_produit'],
            ['supprimer_produit', ['code_barre_actuel' => '123456789'], 'suppression_produit'],
        ];

        $actions = [];
        foreach ($appels as [$outil, $arguments, $typeAttendu]) {
            $resultat = $dispatch->invoke(
                $service,
                $outil,
                $arguments,
                $this->entreprise->id,
                $this->user,
            );

            $this->assertTrue($resultat['succes'], "L'outil {$outil} doit préparer une action.");
            $this->assertSame($typeAttendu, $resultat['action']['type']);
            $actions[$outil] = $resultat['action'];
        }

        $actionsInternes = (new ReflectionProperty($service, 'actions'))->getValue($service);

        $this->assertCount(6, $actionsInternes);
        $this->assertSame('/inventory/categories', $actions['afficher_categories']['route']);
        $this->assertSame('Boissons fraîches', $actions['modifier_categorie']['valeurs']['nom']);
        $this->assertSame('/inventory/products', $actions['afficher_produits']['route']);
        $this->assertSame(900.0, $actions['modifier_produit']['valeurs']['prix_vente']);
        $this->assertSame('123456789', $actions['supprimer_produit']['valeurs']['code_barre_actuel']);
    }

    public function test_supplier_crud_tools_produce_ui_actions_without_direct_write(): void
    {
        $permissions = [
            Permission::create([
                'code' => 'fournisseur.view',
                'nom' => 'Voir les fournisseurs',
                'module' => 'fournisseur',
            ]),
            Permission::create([
                'code' => 'fournisseur.manage',
                'nom' => 'Gerer les fournisseurs',
                'module' => 'fournisseur',
            ]),
        ];
        $this->role->permissions()->sync(array_map(fn (Permission $permission) => $permission->id, $permissions));

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $creation = $dispatch->invoke(
            $service,
            'creer_fournisseur',
            [
                'nom' => 'Grossiste Sahel',
                'telephone' => '+226 70 00 00 01',
                'email' => 'contact@grossiste-sahel.test',
                'adresse' => 'Ouagadougou',
            ],
            $this->entreprise->id,
            $this->user,
        );
        $ouverture = $dispatch->invoke(
            $service,
            'afficher_fournisseurs',
            ['recherche' => 'Grossiste'],
            $this->entreprise->id,
            $this->user,
        );
        $modification = $dispatch->invoke(
            $service,
            'modifier_fournisseur',
            ['nom_actuel' => 'Grossiste Sahel', 'telephone' => '+226 70 00 00 02'],
            $this->entreprise->id,
            $this->user,
        );
        $suppression = $dispatch->invoke(
            $service,
            'supprimer_fournisseur',
            ['telephone_actuel' => '+226 70 00 00 02'],
            $this->entreprise->id,
            $this->user,
        );

        $actions = (new ReflectionProperty($service, 'actions'))->getValue($service);

        $this->assertTrue($creation['succes']);
        $this->assertTrue($ouverture['succes']);
        $this->assertTrue($modification['succes']);
        $this->assertTrue($suppression['succes']);
        $this->assertCount(4, $actions);
        $this->assertSame('creation_fournisseur', $actions[0]['type']);
        $this->assertSame('ouverture_fournisseurs', $actions[1]['type']);
        $this->assertSame('modification_fournisseur', $actions[2]['type']);
        $this->assertSame('suppression_fournisseur', $actions[3]['type']);
        $this->assertSame('/procurement/fournisseurs', $actions[0]['route']);
        $this->assertSame('+226 70 00 00 02', $actions[2]['valeurs']['telephone']);
        $this->assertSame('+226 70 00 00 02', $actions[3]['valeurs']['telephone_actuel']);
        $this->assertDatabaseCount('fournisseurs', 0);
    }

    public function test_supplier_creation_rejects_an_existing_phone_number(): void
    {
        Permission::create([
            'code' => 'fournisseur.manage',
            'nom' => 'Gerer les fournisseurs',
            'module' => 'fournisseur',
        ]);
        $this->role->permissions()->sync(Permission::where('code', 'fournisseur.manage')->pluck('id')->all());

        Fournisseur::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Grossiste existant',
            'telephone' => '+226 70 00 00 01',
            'actif' => 1,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $resultat = $dispatch->invoke(
            $service,
            'creer_fournisseur',
            [
                'nom' => 'Nouveau grossiste',
                'telephone' => '+226 70 00 00 01',
            ],
            $this->entreprise->id,
            $this->user,
        );

        $actions = (new ReflectionProperty($service, 'actions'))->getValue($service);

        $this->assertFalse($resultat['succes']);
        $this->assertCount(0, $actions);
        $this->assertDatabaseCount('fournisseurs', 1);
    }

    public function test_warehouse_crud_tools_produce_ui_actions_without_direct_write(): void
    {
        $permissions = [
            Permission::create([
                'code' => 'entrepot.view',
                'nom' => 'Voir les entrepots',
                'module' => 'entrepot',
            ]),
            Permission::create([
                'code' => 'entrepot.manage',
                'nom' => 'Gerer les entrepots',
                'module' => 'entrepot',
            ]),
        ];
        $this->role->permissions()->sync(array_map(fn (Permission $permission) => $permission->id, $permissions));

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $appels = [
            ['afficher_entrepots', ['recherche' => 'Centre'], 'ouverture_entrepots'],
            ['creer_entrepot', ['nom' => 'Entrepot Sud', 'adresse' => 'Bobo-Dioulasso'], 'creation_entrepot'],
            ['modifier_entrepot', ['nom_actuel' => 'Entrepot Sud', 'adresse' => 'Ouagadougou'], 'modification_entrepot'],
            ['supprimer_entrepot', ['nom_actuel' => 'Entrepot Sud'], 'suppression_entrepot'],
        ];

        foreach ($appels as [$outil, $arguments, $typeAttendu]) {
            $resultat = $dispatch->invoke(
                $service,
                $outil,
                $arguments,
                $this->entreprise->id,
                $this->user,
            );

            $this->assertTrue($resultat['succes']);
            $this->assertSame($typeAttendu, $resultat['action']['type']);
        }

        $actions = (new ReflectionProperty($service, 'actions'))->getValue($service);

        $this->assertCount(4, $actions);
        $this->assertSame('/inventory/warehouses', $actions[0]['route']);
        $this->assertSame('Entrepot Sud', $actions[1]['valeurs']['nom']);
        $this->assertSame('Ouagadougou', $actions[2]['valeurs']['adresse']);
        $this->assertSame('Entrepot Sud', $actions[3]['valeurs']['nom_actuel']);
        $this->assertDatabaseCount('entrepots', 0);
    }

    public function test_variant_crud_tools_produce_ui_actions_without_direct_write(): void
    {
        $permissions = [
            Permission::create([
                'code' => 'produit.view',
                'nom' => 'Voir les produits',
                'module' => 'produit',
            ]),
            Permission::create([
                'code' => 'produit.manage',
                'nom' => 'Gerer les variantes de produits',
                'module' => 'produit',
            ]),
        ];
        $this->role->permissions()->sync(array_map(fn (Permission $permission) => $permission->id, $permissions));

        $categorie = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boissons',
            'actif' => true,
        ]);
        Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => 'Jus d\'orange',
            'unite_mesure' => 'piece',
            'prix_achat' => 500,
            'prix_vente' => 750,
            'a_variantes' => true,
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $appels = [
            ['afficher_variantes', ['produit_nom' => 'Jus d\'orange'], 'ouverture_variantes'],
            ['creer_variante', ['produit_nom' => 'Jus d\'orange', 'nom' => '1 L', 'attributs' => 'Contenance: 1 L'], 'creation_variante'],
            ['modifier_variante', ['nom_actuel' => '1 L', 'produit_nom' => 'Jus d\'orange', 'prix_vente' => 850], 'modification_variante'],
            ['supprimer_variante', ['nom_actuel' => '1 L', 'produit_nom' => 'Jus d\'orange'], 'suppression_variante'],
        ];

        foreach ($appels as [$outil, $arguments, $typeAttendu]) {
            $resultat = $dispatch->invoke(
                $service,
                $outil,
                $arguments,
                $this->entreprise->id,
                $this->user,
            );

            $this->assertTrue($resultat['succes']);
            $this->assertSame($typeAttendu, $resultat['action']['type']);
        }

        $actions = (new ReflectionProperty($service, 'actions'))->getValue($service);

        $this->assertCount(4, $actions);
        $this->assertSame('/inventory/variants', $actions[0]['route']);
        $this->assertSame('Jus d\'orange', $actions[1]['valeurs']['produit_nom']);
        $this->assertSame(850.0, $actions[2]['valeurs']['prix_vente']);
        $this->assertSame('1 L', $actions[3]['valeurs']['nom_actuel']);
        $this->assertDatabaseCount('variantes_produits', 0);
    }

    public function test_expense_crud_tools_produce_ui_actions_without_direct_write(): void
    {
        $permissions = [
            Permission::create([
                'code' => 'depense.view',
                'nom' => 'Voir les depenses',
                'module' => 'depense',
            ]),
            Permission::create([
                'code' => 'depense.manage',
                'nom' => 'Gerer les depenses',
                'module' => 'depense',
            ]),
        ];
        $this->role->permissions()->sync(array_map(fn (Permission $permission) => $permission->id, $permissions));

        CategorieDepense::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Eau et electricite',
            'code_syscohada' => '605',
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $appels = [
            ['afficher_depenses', ['statut' => 'validee'], 'ouverture_depenses'],
            ['creer_depense', [
                'libelle' => 'Facture SONABEL novembre',
                'montant_ht' => 45000,
                'categorie' => 'electricite',
                'mode_paiement' => 'mobile_money',
                'date_depense' => '2026-12-14',
            ], 'creation_depense'],
            ['modifier_depense', [
                'libelle_actuel' => 'Facture SONABEL novembre',
                'montant_ht' => 50000,
                'statut' => 'payee',
            ], 'modification_depense'],
            ['supprimer_depense', [
                'libelle_actuel' => 'Facture SONABEL novembre',
            ], 'suppression_depense'],
        ];

        foreach ($appels as [$outil, $arguments, $typeAttendu]) {
            $resultat = $dispatch->invoke(
                $service,
                $outil,
                $arguments,
                $this->entreprise->id,
                $this->user,
            );

            $this->assertTrue($resultat['succes']);
            $this->assertSame($typeAttendu, $resultat['action']['type']);
        }

        $actions = (new ReflectionProperty($service, 'actions'))->getValue($service);

        $this->assertCount(4, $actions);
        $this->assertSame('/finance/depenses', $actions[0]['route']);
        $this->assertSame('validee', $actions[0]['valeurs']['statut']);
        $this->assertSame(45000.0, $actions[1]['valeurs']['montant_ht']);
        $this->assertSame('605', CategorieDepense::where('nom', 'Eau et electricite')->value('code_syscohada'));
        $this->assertSame(50000.0, $actions[2]['valeurs']['montant_ht']);
        $this->assertSame('Facture SONABEL novembre', $actions[3]['valeurs']['libelle_actuel']);
        $this->assertDatabaseCount('depenses', 0);
    }

    public function test_sale_and_quote_tools_produce_ui_actions_without_direct_write(): void
    {
        $permissions = [
            Permission::create([
                'code' => 'vente.create',
                'nom' => 'Creer une vente',
                'module' => 'vente',
            ]),
            Permission::create([
                'code' => 'devis.manage',
                'nom' => 'Gerer les devis',
                'module' => 'devis',
            ]),
        ];
        $this->role->permissions()->sync(array_map(fn (Permission $permission) => $permission->id, $permissions));

        $categorie = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boissons',
            'actif' => true,
        ]);
        $produit = Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => "Jus d'orange 1 L",
            'unite_mesure' => 'piece',
            'prix_achat' => 500,
            'prix_vente' => 750,
            'a_variantes' => false,
            'actif' => true,
        ]);
        $produitVariable = Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => 'T-shirt',
            'unite_mesure' => 'piece',
            'prix_achat' => 2000,
            'prix_vente' => 3500,
            'a_variantes' => true,
            'actif' => true,
        ]);
        $variante = VarianteProduit::create([
            'produit_id' => $produitVariable->id,
            'nom' => 'Rouge - M',
            'actif' => true,
        ]);
        $client = Client::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Awa Traore',
            'actif' => true,
        ]);
        $entrepot = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boutique',
            'est_principal' => true,
            'actif' => true,
        ]);
        CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Caisse principale',
            'type' => 'caisse',
            'solde_initial' => 0,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);
        CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Orange Money',
            'type' => 'mobile_money',
            'solde_initial' => 0,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $vente = $dispatch->invoke(
            $service,
            'creer_vente',
            [
                'produits' => [
                    ['nom_produit' => "Jus d'orange 1 L", 'quantite' => 2],
                ],
                'nom_client' => 'Awa Traore',
                'entrepot_nom' => 'Boutique',
                'mode_paiement' => 'especes',
                'montant_paye' => 1500,
            ],
            $this->entreprise->id,
            $this->user,
        );

        $devis = $dispatch->invoke(
            $service,
            'creer_devis',
            [
                'produits' => [
                    [
                        'nom_produit' => 'T-shirt',
                        'variante_nom' => 'Rouge - M',
                        'quantite' => 2,
                        'prix_unitaire' => 3500,
                    ],
                ],
                'nom_client' => 'Awa Traore',
                'validite_jours' => 15,
                'notes' => 'Livraison a la boutique',
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertTrue($vente['succes']);
        $this->assertSame('creation_vente', $vente['action']['type']);
        $this->assertSame('/sales/pos', $vente['action']['route']);
        $this->assertSame($entrepot->id, $vente['action']['valeurs']['entrepot_id']);
        $this->assertSame($client->id, $vente['action']['valeurs']['client_id']);
        $this->assertSame($produit->id, $vente['action']['valeurs']['lignes'][0]['produit_id']);
        $this->assertSame(2, $vente['action']['valeurs']['lignes'][0]['quantite']);
        $this->assertSame(1500.0, $vente['action']['valeurs']['montant_paye']);

        $this->assertTrue($devis['succes']);
        $this->assertSame('creation_devis', $devis['action']['type']);
        $this->assertSame('/sales/devis', $devis['action']['route']);
        $this->assertSame($variante->id, $devis['action']['valeurs']['lignes'][0]['variante_id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $devis['action']['valeurs']['date_validite']);

        $this->assertDatabaseCount('ventes', 0);
        $this->assertDatabaseCount('devis', 0);
        $this->assertDatabaseCount('lignes_devis', 0);
        $this->assertDatabaseCount('mouvements_stock', 0);
        $this->assertDatabaseCount('stocks', 0);
    }

    public function test_sale_uses_the_named_payment_account_and_the_requested_amount(): void
    {
        $permission = Permission::create([
            'code' => 'vente.create',
            'nom' => 'Creer une vente',
            'module' => 'vente',
        ]);
        $this->role->permissions()->sync([$permission->id]);

        $categorie = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boissons',
            'actif' => true,
        ]);
        Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => "Jus d'orange 1 L",
            'unite_mesure' => 'piece',
            'prix_achat' => 500,
            'prix_vente' => 750,
            'a_variantes' => false,
            'actif' => true,
        ]);
        Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Entrepot principal',
            'actif' => true,
        ]);
        CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Caisse principale',
            'type' => 'caisse',
            'solde_initial' => 0,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);
        $orangeMoney = CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Orange Money',
            'type' => 'mobile_money',
            'solde_initial' => 0,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);
        $question = new ReflectionProperty($service, 'derniereQuestionUtilisateur');
        $question->setAccessible(true);
        $question->setValue(
            $service,
            "Vends 2 Jus d'orange 1 L depuis l'entrepot Entrepot principal, paiement en especes. 1000 Francs ont ete payes en Orange Money",
        );

        $resultat = $dispatch->invoke(
            $service,
            'creer_vente',
            [
                'produits' => [
                    ['nom_produit' => "Jus d'orange 1 L", 'quantite' => 2],
                ],
                'entrepot_nom' => 'Entrepot principal',
                'mode_paiement' => 'especes',
                'montant_paye' => 1500,
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertTrue($resultat['succes'], $resultat['erreur'] ?? '');
        $this->assertSame('mobile_money', $resultat['action']['valeurs']['mode_paiement']);
        $this->assertSame($orangeMoney->id, $resultat['action']['valeurs']['compte_tresorerie_id']);
        $this->assertSame('Orange Money', $resultat['action']['valeurs']['compte_tresorerie_libelle']);
        $this->assertSame(1000.0, $resultat['action']['valeurs']['montant_paye']);
        $this->assertDatabaseCount('ventes', 0);

        $question->setValue($service, '');
        $resultatCompte = $dispatch->invoke(
            $service,
            'creer_vente',
            [
                'produits' => [
                    ['nom_produit' => "Jus d'orange 1 L", 'quantite' => 2],
                ],
                'entrepot_nom' => 'Entrepot principal',
                'mode_paiement' => 'especes',
                'compte_paiement' => 'Orange Money',
                'montant_paye' => 1000,
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertTrue($resultatCompte['succes'], $resultatCompte['erreur'] ?? '');
        $this->assertSame('mobile_money', $resultatCompte['action']['valeurs']['mode_paiement']);
        $this->assertSame($orangeMoney->id, $resultatCompte['action']['valeurs']['compte_tresorerie_id']);
    }

    public function test_sale_rejects_a_missing_payment_method_instead_of_defaulting_to_cash(): void
    {
        $permission = Permission::create([
            'code' => 'vente.create',
            'nom' => 'Creer une vente',
            'module' => 'vente',
        ]);
        $this->role->permissions()->sync([$permission->id]);

        $categorie = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boissons',
            'actif' => true,
        ]);
        Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => "Jus d'orange 1 L",
            'unite_mesure' => 'piece',
            'prix_achat' => 500,
            'prix_vente' => 750,
            'a_variantes' => false,
            'actif' => true,
        ]);
        Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Entrepot principal',
            'actif' => true,
        ]);
        CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Caisse principale',
            'type' => 'caisse',
            'solde_initial' => 0,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);
        CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Orange Money',
            'type' => 'mobile_money',
            'solde_initial' => 0,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $resultat = $dispatch->invoke(
            $service,
            'creer_vente',
            [
                'produits' => [
                    ['nom_produit' => "Jus d'orange 1 L", 'quantite' => 2],
                ],
                'entrepot_nom' => 'Entrepot principal',
                'mode_paiement' => 'mobile_money',
                'compte_paiement' => 'Wave',
                'montant_paye' => 1000,
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertFalse($resultat['succes']);
        $this->assertStringContainsString('Wave', $resultat['erreur']);
        $this->assertStringContainsString('Orange Money', $resultat['erreur']);
        $this->assertArrayNotHasKey('action', $resultat);
        $this->assertDatabaseCount('ventes', 0);

        $sansMode = $dispatch->invoke(
            $service,
            'creer_vente',
            [
                'produits' => [
                    ['nom_produit' => "Jus d'orange 1 L", 'quantite' => 2],
                ],
                'entrepot_nom' => 'Entrepot principal',
                'montant_paye' => 1000,
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertFalse($sansMode['succes']);
        $this->assertStringContainsString('mode de paiement', $sansMode['erreur']);
    }

    public function test_sale_can_prepare_multiple_payments_with_each_account_checked(): void
    {
        $permission = Permission::create([
            'code' => 'vente.create',
            'nom' => 'Creer une vente',
            'module' => 'vente',
        ]);
        $this->role->permissions()->sync([$permission->id]);

        $categorie = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boissons',
            'actif' => true,
        ]);
        Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => "Jus d'orange 1 L",
            'unite_mesure' => 'piece',
            'prix_achat' => 500,
            'prix_vente' => 750,
            'a_variantes' => false,
            'actif' => true,
        ]);
        Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Entrepot principal',
            'actif' => true,
        ]);
        $caisse = CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Caisse principale',
            'type' => 'caisse',
            'solde_initial' => 0,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);
        $orangeMoney = CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Orange Money',
            'type' => 'mobile_money',
            'solde_initial' => 0,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $resultat = $dispatch->invoke(
            $service,
            'creer_vente',
            [
                'produits' => [
                    ['nom_produit' => "Jus d'orange 1 L", 'quantite' => 2],
                ],
                'entrepot_nom' => 'Entrepot principal',
                'paiements' => [
                    ['mode_paiement' => 'especes', 'compte_paiement' => 'Caisse principale', 'montant' => 500],
                    ['mode_paiement' => 'mobile_money', 'compte_paiement' => 'Orange Money', 'montant' => 500],
                ],
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertTrue($resultat['succes'], $resultat['erreur'] ?? '');
        $this->assertSame(1000.0, $resultat['action']['valeurs']['montant_paye']);
        $this->assertCount(2, $resultat['action']['valeurs']['paiements']);
        $this->assertSame($caisse->id, $resultat['action']['valeurs']['paiements'][0]['compte_tresorerie_id']);
        $this->assertSame('especes', $resultat['action']['valeurs']['paiements'][0]['mode_paiement']);
        $this->assertSame($orangeMoney->id, $resultat['action']['valeurs']['paiements'][1]['compte_tresorerie_id']);
        $this->assertSame('mobile_money', $resultat['action']['valeurs']['paiements'][1]['mode_paiement']);
        $this->assertDatabaseCount('ventes', 0);
    }

    public function test_sale_tool_requires_an_explicit_variant_for_a_variable_product(): void
    {
        Permission::create([
            'code' => 'vente.create',
            'nom' => 'Creer une vente',
            'module' => 'vente',
        ]);
        $this->role->permissions()->sync(Permission::where('code', 'vente.create')->pluck('id')->all());

        $categorie = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Vetements',
            'actif' => true,
        ]);
        $produit = Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => 'T-shirt',
            'unite_mesure' => 'piece',
            'prix_achat' => 2000,
            'prix_vente' => 3500,
            'a_variantes' => true,
            'actif' => true,
        ]);
        VarianteProduit::create([
            'produit_id' => $produit->id,
            'nom' => 'Rouge - M',
            'actif' => true,
        ]);
        Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boutique',
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $resultat = $dispatch->invoke(
            $service,
            'creer_vente',
            [
                'produits' => [
                    ['nom_produit' => 'T-shirt', 'quantite' => 1],
                ],
                'mode_paiement' => 'especes',
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertFalse($resultat['succes']);
        $this->assertStringContainsString('variantes', $resultat['erreurs'][0]);
        $this->assertDatabaseCount('ventes', 0);
    }

    public function test_stock_movement_tools_produce_ui_actions_without_direct_write(): void
    {
        $permissions = [
            Permission::create([
                'code' => 'stock.view',
                'nom' => 'Voir le stock',
                'module' => 'stock',
            ]),
            Permission::create([
                'code' => 'stock.create',
                'nom' => 'Enregistrer un mouvement de stock',
                'module' => 'stock',
            ]),
        ];
        $this->role->permissions()->sync(array_map(fn (Permission $permission) => $permission->id, $permissions));

        $categorie = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boissons',
            'actif' => true,
        ]);
        $produit = Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => 'Jus d\'orange 1 L',
            'unite_mesure' => 'piece',
            'prix_achat' => 500,
            'prix_vente' => 750,
            'a_variantes' => false,
            'actif' => true,
        ]);
        $boutique = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boutique',
            'actif' => true,
        ]);
        $reserve = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Reserve',
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $appels = [
            ['afficher_mouvements_stock', [
                'produit_nom' => 'Jus d\'orange 1 L',
                'type' => 'transfert',
                'entrepot_nom' => 'Boutique',
            ], 'ouverture_mouvements_stock'],
            ['creer_mouvement_stock', [
                'type' => 'entree',
                'produit_nom' => 'Jus d\'orange 1 L',
                'entrepot_nom' => 'Boutique',
                'quantite' => 12,
                'prix_achat_unitaire' => 500,
            ], 'creation_mouvement_stock'],
            ['creer_mouvement_stock', [
                'type' => 'transfert',
                'produit_nom' => 'Jus d\'orange 1 L',
                'entrepot_nom' => 'Boutique',
                'entrepot_destination_nom' => 'Reserve',
                'quantite' => 5,
            ], 'creation_mouvement_stock'],
            ['creer_mouvement_stock', [
                'type' => 'ajustement',
                'produit_nom' => 'Jus d\'orange 1 L',
                'entrepot_nom' => 'Boutique',
                'quantite' => 2,
                'sens' => 'positif',
                'motif' => 'Correction inventaire',
            ], 'creation_mouvement_stock'],
        ];

        foreach ($appels as [$outil, $arguments, $typeAttendu]) {
            $resultat = $dispatch->invoke(
                $service,
                $outil,
                $arguments,
                $this->entreprise->id,
                $this->user,
            );

            $this->assertTrue($resultat['succes'], "L'outil {$outil} doit preparer une action.");
            $this->assertSame($typeAttendu, $resultat['action']['type']);
        }

        $actions = (new ReflectionProperty($service, 'actions'))->getValue($service);

        $this->assertCount(4, $actions);
        $this->assertSame('/inventory/mouvements', $actions[0]['route']);
        $this->assertSame($produit->id, $actions[0]['valeurs']['produit_id']);
        $this->assertSame($boutique->id, $actions[0]['valeurs']['entrepot_id']);
        $this->assertSame(12, $actions[1]['valeurs']['quantite']);
        $this->assertSame(500.0, (float) $actions[1]['valeurs']['prix_achat_unitaire']);
        $this->assertSame($reserve->id, $actions[2]['valeurs']['entrepot_destination_id']);
        $this->assertSame('positif', $actions[3]['valeurs']['sens']);
        $this->assertDatabaseCount('mouvements_stock', 0);
        $this->assertDatabaseCount('stocks', 0);
    }

    public function test_stock_movement_requires_an_explicit_variant_for_a_variable_product(): void
    {
        $permissions = [
            Permission::create([
                'code' => 'stock.create',
                'nom' => 'Enregistrer un mouvement de stock',
                'module' => 'stock',
            ]),
            Permission::create([
                'code' => 'stock.view',
                'nom' => 'Voir le stock',
                'module' => 'stock',
            ]),
        ];
        $this->role->permissions()->sync(array_map(fn (Permission $permission) => $permission->id, $permissions));

        $categorie = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Vetements',
            'actif' => true,
        ]);
        $produit = Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => 'T-shirt',
            'unite_mesure' => 'piece',
            'prix_achat' => 2000,
            'prix_vente' => 3500,
            'a_variantes' => true,
            'actif' => true,
        ]);
        VarianteProduit::create([
            'produit_id' => $produit->id,
            'nom' => 'Rouge - M',
            'actif' => true,
        ]);
        Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boutique',
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $resultat = $dispatch->invoke(
            $service,
            'creer_mouvement_stock',
            [
                'type' => 'entree',
                'produit_nom' => 'T-shirt',
                'entrepot_nom' => 'Boutique',
                'quantite' => 3,
            ],
            $this->entreprise->id,
            $this->user,
        );

        $actions = (new ReflectionProperty($service, 'actions'))->getValue($service);

        $this->assertFalse($resultat['succes']);
        $this->assertStringContainsString('variante', $resultat['erreur']);
        $this->assertCount(0, $actions);
        $this->assertDatabaseCount('mouvements_stock', 0);
    }

    public function test_expense_date_normalizer_handles_french_months_and_numeric_formats(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10, 0, 0));

        try {
            $service = $this->app->make(AiChatService::class);
            $normaliser = new ReflectionMethod($service, 'normaliserDateDepense');
            $normaliser->setAccessible(true);

            $cas = [
                'juillet' => '2026-07-01',
                'juillet 2026' => '2026-07-01',
                'en juillet 2026' => '2026-07-01',
                'le 15 juillet 2026' => '2026-07-15',
                '01/07/2026' => '2026-07-01',
                '2026-07' => '2026-07-01',
                '07/2026' => '2026-07-01',
                '2026-07-01' => '2026-07-01',
                'décembre' => '2026-12-01',
                "aujourd’hui" => '2026-12-14',
                'hier' => '2026-12-13',
            ];

            foreach ($cas as $saisie => $attendu) {
                $this->assertSame(
                    $attendu,
                    $normaliser->invoke($service, $saisie),
                    "La date « {$saisie} » doit donner {$attendu}.",
                );
            }

            $this->assertSame('2026-07-31', $normaliser->invoke($service, 'juillet', true));
            $this->assertNull($normaliser->invoke($service, '32/13/2026'));
            $this->assertNull($normaliser->invoke($service, 'juillet prochain'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_expense_creation_uses_the_month_found_in_the_request(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10, 0, 0));

        try {
            $permission = Permission::create([
                'code' => 'depense.manage',
                'nom' => 'Gerer les depenses',
                'module' => 'depense',
            ]);
            $this->role->permissions()->sync([$permission->id]);

            CategorieDepense::create([
                'entreprise_id' => $this->entreprise->id,
                'nom' => 'Eau, electricite et telecoms',
                'code_syscohada' => '605',
                'actif' => true,
            ]);

            $service = $this->app->make(AiChatService::class);
            $dispatch = new ReflectionMethod($service, 'dispatchTool');
            $dispatch->setAccessible(true);

            $resultat = $dispatch->invoke(
                $service,
                'creer_depense',
                [
                    'libelle' => 'Facture SONABEL juillet',
                    'montant_ht' => 45666,
                    'categorie' => 'electricite',
                    'mode_paiement' => 'mobile_money',
                    'date_depense' => 'juillet',
                ],
                $this->entreprise->id,
                $this->user,
            );

            $this->assertTrue($resultat['succes']);
            $this->assertSame('creation_depense', $resultat['action']['type']);
            $this->assertSame('2026-07-01', $resultat['action']['valeurs']['date_depense']);
            $this->assertSame(45666.0, $resultat['action']['valeurs']['montant_ht']);
            $this->assertDatabaseCount('depenses', 0);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_expense_date_defaults_today_only_when_it_is_omitted(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10, 0, 0));

        try {
            $permission = Permission::create([
                'code' => 'depense.manage',
                'nom' => 'Gerer les depenses',
                'module' => 'depense',
            ]);
            $this->role->permissions()->sync([$permission->id]);

            CategorieDepense::create([
                'entreprise_id' => $this->entreprise->id,
                'nom' => 'Eau, electricite et telecoms',
                'code_syscohada' => '605',
                'actif' => true,
            ]);

            $service = $this->app->make(AiChatService::class);
            $dispatch = new ReflectionMethod($service, 'dispatchTool');
            $dispatch->setAccessible(true);

            $sansDate = $dispatch->invoke(
                $service,
                'creer_depense',
                [
                    'libelle' => 'Facture sans date',
                    'montant_ht' => 1000,
                    'categorie' => 'electricite',
                ],
                $this->entreprise->id,
                $this->user,
            );

            $dateInvalide = $dispatch->invoke(
                $service,
                'creer_depense',
                [
                    'libelle' => 'Facture date invalide',
                    'montant_ht' => 1000,
                    'categorie' => 'electricite',
                    'date_depense' => '32/13/2026',
                ],
                $this->entreprise->id,
                $this->user,
            );

            $this->assertTrue($sansDate['succes']);
            $this->assertSame('2026-12-14', $sansDate['action']['valeurs']['date_depense']);
            $this->assertFalse($dateInvalide['succes']);
            $this->assertStringContainsString('date', $dateInvalide['erreur']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_system_prompt_contains_the_current_date(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10, 0, 0));

        try {
            $service = $this->app->make(AiChatService::class);
            $prompt = new ReflectionMethod($service, 'systemPrompt');
            $prompt->setAccessible(true);

            $contenu = $prompt->invoke($service);

            $this->assertStringContainsString('Date du jour : 2026-12-14.', $contenu);
            $this->assertStringContainsString('date_depense', $contenu);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_a_french_month_resolves_to_the_full_month_for_listing(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10, 0, 0));

        try {
            $service = $this->app->make(AiChatService::class);
            $resoudre = new ReflectionMethod($service, 'resolveDateRange');
            $resoudre->setAccessible(true);

            [$debut, $fin] = $resoudre->invoke($service, ['date' => 'juillet'], 'mois');

            $this->assertSame('2026-07-01', $debut->toDateString());
            $this->assertSame('2026-07-31', $fin->toDateString());

            [$debut, $fin] = $resoudre->invoke(
                $service,
                ['date_debut' => 'juillet', 'date_fin' => 'juillet 2026'],
                'mois',
            );

            $this->assertSame('2026-07-01', $debut->toDateString());
            $this->assertSame('2026-07-31', $fin->toDateString());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_stock_movement_resolves_names_ignoring_apostrophes_and_accents(): void
    {
        $permissions = [
            Permission::create([
                'code' => 'stock.create',
                'nom' => 'Enregistrer un mouvement de stock',
                'module' => 'stock',
            ]),
            Permission::create([
                'code' => 'stock.view',
                'nom' => 'Voir le stock',
                'module' => 'stock',
            ]),
        ];
        $this->role->permissions()->sync(array_map(fn (Permission $permission) => $permission->id, $permissions));

        $categorie = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boissons',
            'actif' => true,
        ]);
        $produit = Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => 'Jus d’orange 1 L',
            'unite_mesure' => 'piece',
            'prix_achat' => 500,
            'prix_vente' => 750,
            'a_variantes' => false,
            'actif' => true,
        ]);
        Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => 'Jus d’orange',
            'unite_mesure' => 'piece',
            'prix_achat' => 500,
            'prix_vente' => 750,
            'a_variantes' => false,
            'actif' => true,
        ]);
        Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => 'Jus d’orange 10 L',
            'unite_mesure' => 'piece',
            'prix_achat' => 5000,
            'prix_vente' => 7500,
            'a_variantes' => false,
            'actif' => true,
        ]);
        Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => 'Jus d’orange 1.5 L',
            'unite_mesure' => 'piece',
            'prix_achat' => 750,
            'prix_vente' => 1100,
            'a_variantes' => false,
            'actif' => true,
        ]);
        $entrepot = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Entrepôt principal',
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $resultat = $dispatch->invoke(
            $service,
            'creer_mouvement_stock',
            [
                'type' => 'entree',
                'produit_nom' => "Jus d'orange 1 L",
                'entrepot_nom' => 'Entrepot principal',
                'quantite' => 3,
                'motif' => 'reajustement',
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertTrue($resultat['succes'], $resultat['erreur'] ?? '');
        $this->assertSame('creation_mouvement_stock', $resultat['action']['type']);
        $this->assertSame($produit->id, $resultat['action']['valeurs']['produit_id']);
        $this->assertSame($entrepot->id, $resultat['action']['valeurs']['entrepot_id']);
        $this->assertSame(3, $resultat['action']['valeurs']['quantite']);
        $this->assertSame('reajustement', $resultat['action']['valeurs']['motif']);
        $this->assertDatabaseCount('mouvements_stock', 0);

        foreach (['Jus orange 1L', 'Jus orange 1 L'] as $nomSaisi) {
            $resultatCompact = $dispatch->invoke(
                $service,
                'creer_mouvement_stock',
                [
                    'type' => 'entree',
                    'produit_nom' => $nomSaisi,
                    'entrepot_nom' => 'Entrepot principal',
                    'quantite' => 3,
                    'motif' => 'reajustement',
                ],
                $this->entreprise->id,
                $this->user,
            );

            $this->assertTrue($resultatCompact['succes'], $resultatCompact['erreur'] ?? '');
            $this->assertSame($produit->id, $resultatCompact['action']['valeurs']['produit_id']);
        }

        $stock = $dispatch->invoke(
            $service,
            'verifier_stock',
            ['nom_produit' => 'Jus orange 1L'],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertTrue($stock['trouve']);
        $this->assertCount(1, $stock['produits']);
        $this->assertSame($produit->nom, $stock['produits'][0]['nom']);
    }

    public function test_sale_and_invoice_payment_tools_use_explicit_accounts_and_amounts(): void
    {
        $this->autoriser('vente.create', 'facture.manage');

        $entrepot = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boutique',
            'actif' => true,
        ]);
        $caisse = CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Caisse principale',
            'type' => 'caisse',
            'solde_initial' => 0,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);
        $orange = CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Orange Money',
            'type' => 'mobile_money',
            'solde_initial' => 0,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);
        $banque = CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Banque principale',
            'type' => 'banque',
            'solde_initial' => 0,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);

        $vente = Vente::create([
            'entreprise_id' => $this->entreprise->id,
            'entrepot_id' => $entrepot->id,
            'numero' => 'V-1001',
            'type' => 'vente',
            'statut' => 'validee',
            'sous_total' => 1500,
            'total' => 1500,
            'statut_paiement' => 'impayee',
            'montant_paye' => 0,
            'user_id' => $this->user->id,
        ]);
        $facture = Facture::create([
            'entreprise_id' => $this->entreprise->id,
            'numero' => 'F-1001',
            'date_emission' => now()->toDateString(),
            'statut' => 'envoyee',
            'total_ht' => 2000,
            'total_ttc' => 2000,
            'statut_paiement' => 'impayee',
            'montant_paye' => 0,
            'user_id' => $this->user->id,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $paiement = $dispatch->invoke(
            $service,
            'enregistrer_paiement_vente',
            [
                'vente_reference' => 'V-1001',
                'montant' => 700,
                'mode_paiement' => 'mobile_money',
                'compte_paiement' => 'Orange Money',
                'recu_de' => 1000,
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertTrue($paiement['succes'], $paiement['erreur'] ?? '');
        $this->assertSame('paiement_vente_ia', $paiement['action']['type']);
        $this->assertSame('mobile_money', $paiement['action']['valeurs']['mode_paiement']);
        $this->assertSame($orange->id, $paiement['action']['valeurs']['compte_tresorerie_id']);
        $this->assertSame(700.0, $paiement['action']['valeurs']['montant']);
        $this->assertSame(1500.0, $paiement['action']['valeurs']['reste_du']);
        $this->assertDatabaseCount('paiements_vente', 0);

        $sansMode = $dispatch->invoke(
            $service,
            'enregistrer_paiement_vente',
            ['vente_reference' => 'V-1001', 'montant' => 100],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertFalse($sansMode['succes']);
        $this->assertStringContainsString('mode de paiement', $sansMode['erreur']);

        $tropEleve = $dispatch->invoke(
            $service,
            'enregistrer_paiement_vente',
            [
                'vente_reference' => 'V-1001',
                'montant' => 1600,
                'mode_paiement' => 'especes',
                'compte_paiement' => 'Caisse principale',
            ],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertFalse($tropEleve['succes']);
        $this->assertStringContainsString('1500', $tropEleve['erreur']);

        $paiementFacture = $dispatch->invoke(
            $service,
            'enregistrer_paiement_facture',
            [
                'facture_reference' => 'F-1001',
                'montant' => 500,
                'mode_paiement' => 'cheque',
                'compte_paiement' => 'Banque principale',
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertTrue($paiementFacture['succes'], $paiementFacture['erreur'] ?? '');
        $this->assertSame('paiement_facture_ia', $paiementFacture['action']['type']);
        $this->assertSame('cheque', $paiementFacture['action']['valeurs']['mode_paiement']);
        $this->assertSame($banque->id, $paiementFacture['action']['valeurs']['compte_tresorerie_id']);
        $this->assertSame(500.0, $paiementFacture['action']['valeurs']['montant']);
        $this->assertDatabaseCount('paiements_facture', 0);
    }

    public function test_sale_credit_note_tool_rejects_quantity_above_the_original_line(): void
    {
        $this->autoriser('vente.annuler');

        $categorie = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boissons',
            'actif' => true,
        ]);
        $produit = Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => 'Jus orange 1L',
            'unite_mesure' => 'piece',
            'prix_achat' => 500,
            'prix_vente' => 750,
            'a_variantes' => false,
            'actif' => true,
        ]);
        $entrepot = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boutique',
            'actif' => true,
        ]);
        $vente = Vente::create([
            'entreprise_id' => $this->entreprise->id,
            'entrepot_id' => $entrepot->id,
            'numero' => 'V-AVOIR',
            'type' => 'vente',
            'statut' => 'validee',
            'sous_total' => 1500,
            'total' => 1500,
            'statut_paiement' => 'payee',
            'montant_paye' => 1500,
            'user_id' => $this->user->id,
        ]);
        LigneVente::create([
            'vente_id' => $vente->id,
            'produit_id' => $produit->id,
            'quantite' => 2,
            'prix_unitaire' => 750,
            'total_ligne' => 1500,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $trop = $dispatch->invoke(
            $service,
            'creer_avoir_vente',
            [
                'vente_reference' => 'V-AVOIR',
                'produits' => [
                    ['nom_produit' => 'Jus orange 1L', 'quantite' => 3],
                ],
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertArrayHasKey('succes', $trop, $trop['erreur'] ?? json_encode($trop));
        $this->assertFalse($trop['succes']);
        $this->assertStringContainsString('trop', $trop['erreurs'][0]);
        $this->assertDatabaseCount('ventes', 1);

        $valide = $dispatch->invoke(
            $service,
            'creer_avoir_vente',
            [
                'vente_reference' => 'V-AVOIR',
                'produits' => [
                    ['nom_produit' => 'Jus orange 1L', 'quantite' => 1],
                ],
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertArrayHasKey('succes', $valide, $valide['erreur'] ?? json_encode($valide));
        $this->assertTrue($valide['succes'], $valide['erreurs'][0] ?? '');
        $this->assertSame('creation_avoir_ia', $valide['action']['type']);
        $this->assertFalse($valide['action']['valeurs']['confirmation_requise']);
        $this->assertSame(1, $valide['action']['valeurs']['lignes'][0]['quantite']);
        $this->assertDatabaseCount('ventes', 1);
    }

    public function test_quote_tools_enforce_transitions_before_conversion(): void
    {
        $this->autoriser('devis.manage');

        $devis = Devis::create([
            'entreprise_id' => $this->entreprise->id,
            'numero' => 'D-1001',
            'date_emission' => now()->toDateString(),
            'date_validite' => now()->addDays(15)->toDateString(),
            'statut' => 'brouillon',
            'sous_total' => 1000,
            'total_ht' => 1000,
            'total_ttc' => 1000,
            'user_id' => $this->user->id,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $saut = $dispatch->invoke(
            $service,
            'modifier_statut_devis',
            ['devis_reference' => 'D-1001', 'statut' => 'accepte'],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertFalse($saut['succes']);
        $this->assertStringContainsString('Transition impossible', $saut['erreur']);

        $envoi = $dispatch->invoke(
            $service,
            'modifier_statut_devis',
            ['devis_reference' => 'D-1001', 'statut' => 'envoye'],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($envoi['succes'], $envoi['erreur'] ?? '');
        $this->assertSame('changement_statut_devis_ia', $envoi['action']['type']);

        $devis->update(['statut' => 'envoye']);
        $conversionTropTot = $dispatch->invoke(
            $service,
            'convertir_devis_facture',
            ['devis_reference' => 'D-1001'],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertFalse($conversionTropTot['succes']);

        $devis->update(['statut' => 'accepte']);
        $conversion = $dispatch->invoke(
            $service,
            'convertir_devis_facture',
            ['devis_reference' => 'D-1001'],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($conversion['succes'], $conversion['erreur'] ?? '');
        $this->assertSame('conversion_devis_facture_ia', $conversion['action']['type']);
        $this->assertDatabaseCount('devis', 1);
        $this->assertDatabaseCount('factures', 0);
    }

    public function test_cash_session_tools_prepare_open_and_close_actions(): void
    {
        $this->autoriser('caisse.manage');

        $entrepot = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boutique caisse',
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $ouverture = $dispatch->invoke(
            $service,
            'ouvrir_session_caisse',
            ['entrepot_nom' => 'Boutique caisse', 'montant_initial' => 500],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($ouverture['succes'], $ouverture['erreur'] ?? '');
        $this->assertSame('ouverture_session_caisse_ia', $ouverture['action']['type']);
        $this->assertSame($entrepot->id, $ouverture['action']['valeurs']['entrepot_id']);
        $this->assertSame(500.0, $ouverture['action']['valeurs']['montant_initial']);

        $session = SessionCaisse::create([
            'entreprise_id' => $this->entreprise->id,
            'entrepot_id' => $entrepot->id,
            'user_id' => $this->user->id,
            'statut' => 'ouverte',
            'montant_initial' => 500,
        ]);

        $fermeture = $dispatch->invoke(
            $service,
            'fermer_session_caisse',
            ['entrepot_nom' => 'Boutique caisse', 'montant_final_compte' => 700],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($fermeture['succes'], $fermeture['erreur'] ?? '');
        $this->assertSame('fermeture_session_caisse_ia', $fermeture['action']['type']);
        $this->assertSame($session->id, $fermeture['action']['valeurs']['session_id']);
        $this->assertFalse($fermeture['action']['valeurs']['confirmation_requise']);

        $dejaOuverte = $dispatch->invoke(
            $service,
            'ouvrir_session_caisse',
            ['entrepot_nom' => 'Boutique caisse', 'montant_initial' => 0],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertFalse($dejaOuverte['succes']);
    }

    public function test_reception_and_supplier_payment_tools_use_explicit_payment_account(): void
    {
        $this->autoriser('reception.create', 'reception.paiement');

        $fournisseur = Fournisseur::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Grossiste Sahel',
            'actif' => true,
        ]);
        $entrepot = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Reserve',
            'actif' => true,
        ]);
        $categorie = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boissons',
            'actif' => true,
        ]);
        $produit = Produit::create([
            'entreprise_id' => $this->entreprise->id,
            'categorie_id' => $categorie->id,
            'nom' => 'Jus orange 1L',
            'unite_mesure' => 'piece',
            'prix_achat' => 500,
            'prix_vente' => 750,
            'a_variantes' => false,
            'actif' => true,
        ]);
        $orange = CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Orange Money',
            'type' => 'mobile_money',
            'solde_initial' => 0,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $reception = $dispatch->invoke(
            $service,
            'creer_reception_fournisseur',
            [
                'fournisseur_nom' => 'Grossiste Sahel',
                'entrepot_nom' => 'Reserve',
                'reference_facture' => 'FAC-2026-01',
                'produits' => [
                    ['nom_produit' => 'Jus orange 1L', 'quantite' => 2, 'prix_achat_unitaire' => 500],
                ],
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertTrue($reception['succes'], $reception['erreur'] ?? '');
        $this->assertSame('creation_reception_ia', $reception['action']['type']);
        $this->assertSame($fournisseur->id, $reception['action']['valeurs']['fournisseur_id']);
        $this->assertSame($entrepot->id, $reception['action']['valeurs']['entrepot_id']);
        $this->assertSame(1000.0, $reception['action']['valeurs']['montant_total']);
        $this->assertSame($produit->id, $reception['action']['valeurs']['lignes'][0]['produit_id']);

        $receptionPersistee = ReceptionFournisseur::create([
            'entreprise_id' => $this->entreprise->id,
            'fournisseur_id' => $fournisseur->id,
            'entrepot_id' => $entrepot->id,
            'reference_facture' => 'FAC-2026-01',
            'total_ht' => 1000,
            'montant_total' => 1000,
            'montant_paye' => 0,
            'montant_avoirs_imputes' => 0,
            'statut_paiement' => 'impayee',
            'user_id' => $this->user->id,
        ]);

        $paiement = $dispatch->invoke(
            $service,
            'enregistrer_paiement_fournisseur',
            [
                'reception_reference' => 'FAC-2026-01',
                'montant' => 400,
                'mode_paiement' => 'mobile_money',
                'compte_paiement' => 'Orange Money',
            ],
            $this->entreprise->id,
            $this->user,
        );

        $this->assertTrue($paiement['succes'], $paiement['erreur'] ?? '');
        $this->assertSame('paiement_fournisseur_ia', $paiement['action']['type']);
        $this->assertSame($receptionPersistee->id, $paiement['action']['valeurs']['reception_id']);
        $this->assertSame('mobile_money', $paiement['action']['valeurs']['mode_paiement']);
        $this->assertSame($orange->id, $paiement['action']['valeurs']['compte_tresorerie_id']);
        $this->assertSame(400.0, $paiement['action']['valeurs']['montant']);
        $this->assertDatabaseCount('paiements_dette_fournisseur', 0);
    }

    public function test_treasury_and_vat_tools_prepare_actions_with_named_accounts(): void
    {
        $this->autoriser('tresorerie.manage', 'tva.manage');

        $caisse = CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Caisse principale',
            'type' => 'caisse',
            'solde_initial' => 10000,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);
        $orange = CompteTresorerie::create([
            'entreprise_id' => $this->entreprise->id,
            'libelle' => 'Orange Money',
            'type' => 'mobile_money',
            'solde_initial' => 0,
            'devise' => 'XOF',
            'est_defaut' => true,
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $mouvement = $dispatch->invoke(
            $service,
            'creer_mouvement_tresorerie',
            [
                'compte_libelle' => 'Caisse principale',
                'sens' => 'entree',
                'montant' => 2500,
                'libelle' => 'Apport exploitant',
                'type_operation' => 'apport_capital',
            ],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($mouvement['succes'], $mouvement['erreur'] ?? '');
        $this->assertSame('creation_mouvement_tresorerie_ia', $mouvement['action']['type']);
        $this->assertSame($caisse->id, $mouvement['action']['valeurs']['compte_tresorerie_id']);

        $virement = $dispatch->invoke(
            $service,
            'creer_virement_tresorerie',
            [
                'compte_source_libelle' => 'Caisse principale',
                'compte_destination_libelle' => 'Orange Money',
                'montant' => 1000,
                'libelle' => 'Depot Orange Money',
            ],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($virement['succes'], $virement['erreur'] ?? '');
        $this->assertSame('creation_virement_tresorerie_ia', $virement['action']['type']);
        $this->assertSame($caisse->id, $virement['action']['valeurs']['compte_source_id']);
        $this->assertSame($orange->id, $virement['action']['valeurs']['compte_destination_id']);

        $generation = $dispatch->invoke(
            $service,
            'gerer_declaration_tva',
            [
                'operation' => 'generer',
                'periode_debut' => '2026-11-01',
                'periode_fin' => '2026-11-30',
            ],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($generation['succes'], $generation['erreur'] ?? '');
        $this->assertSame('gestion_declaration_tva_ia', $generation['action']['type']);
        $this->assertSame('generer', $generation['action']['valeurs']['operation']);

        $declaration = DeclarationTva::create([
            'entreprise_id' => $this->entreprise->id,
            'numero' => 'TVA-2026-11',
            'periode_debut' => '2026-11-01',
            'periode_fin' => '2026-11-30',
            'tva_collectee' => 1800,
            'tva_nette_a_payer' => 1800,
            'statut' => 'brouillon',
            'user_id' => $this->user->id,
        ]);

        $declarationAction = $dispatch->invoke(
            $service,
            'gerer_declaration_tva',
            ['operation' => 'declarer', 'declaration_reference' => 'TVA-2026-11'],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($declarationAction['succes'], $declarationAction['erreur'] ?? '');
        $this->assertSame('declarer', $declarationAction['action']['valeurs']['operation']);
        $this->assertSame(1800.0, $declarationAction['action']['valeurs']['montant']);

        $declaration->update(['statut' => 'declaree']);
        $paiement = $dispatch->invoke(
            $service,
            'gerer_declaration_tva',
            [
                'operation' => 'payer',
                'declaration_reference' => 'TVA-2026-11',
                'mode_paiement' => 'mobile_money',
                'compte_paiement' => 'Orange Money',
            ],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($paiement['succes'], $paiement['erreur'] ?? '');
        $this->assertSame('payer', $paiement['action']['valeurs']['operation']);
        $this->assertSame($orange->id, $paiement['action']['valeurs']['compte_tresorerie_id']);
        $this->assertDatabaseCount('mouvements_tresorerie', 0);
    }

    public function test_asset_and_accounting_period_tools_never_close_automatically(): void
    {
        $this->autoriser('immobilisation.manage', 'exercice.manage');

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $creationImmobilisation = $dispatch->invoke(
            $service,
            'creer_immobilisation',
            [
                'libelle' => 'Ordinateur de caisse',
                'compte_syscohada' => '2441',
                'date_acquisition' => now()->subMonths(13)->toDateString(),
                'date_mise_en_service' => now()->subMonths(13)->toDateString(),
                'valeur_acquisition' => 600000,
                'valeur_residuelle' => 0,
                'duree_mois' => 60,
            ],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($creationImmobilisation['succes'], $creationImmobilisation['erreur'] ?? '');
        $this->assertSame('creation_immobilisation_ia', $creationImmobilisation['action']['type']);

        $immobilisation = Immobilisation::create([
            'entreprise_id' => $this->entreprise->id,
            'user_id' => $this->user->id,
            'numero' => 'IMM-1001',
            'libelle' => 'Ordinateur de caisse',
            'compte_syscohada' => '2441',
            'date_acquisition' => now()->subMonths(13)->toDateString(),
            'date_mise_en_service' => now()->subMonths(13)->toDateString(),
            'valeur_acquisition' => 600000,
            'valeur_residuelle' => 0,
            'duree_mois' => 60,
            'annulee' => false,
        ]);

        $dotation = $dispatch->invoke(
            $service,
            'enregistrer_amortissement_immobilisation',
            ['immobilisation_reference' => 'IMM-1001', 'periode_fin' => now()->toDateString()],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($dotation['succes'], $dotation['erreur'] ?? '');
        $this->assertSame('amortissement_immobilisation_ia', $dotation['action']['type']);
        $this->assertFalse($dotation['action']['valeurs']['confirmation_requise']);
        $this->assertSame($immobilisation->id, $dotation['action']['valeurs']['immobilisation_id']);
        $this->assertDatabaseCount('amortissements', 0);

        $creationExercice = $dispatch->invoke(
            $service,
            'creer_exercice_comptable',
            [
                'date_debut' => '2027-01-01',
                'date_fin' => '2027-12-31',
                'soldes' => [
                    ['compte_syscohada' => '101', 'libelle' => 'Capital', 'debit' => 0, 'credit' => 100000],
                    ['compte_syscohada' => '512', 'libelle' => 'Banque', 'debit' => 100000, 'credit' => 0],
                ],
            ],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($creationExercice['succes'], $creationExercice['erreur'] ?? '');
        $this->assertSame('creation_exercice_comptable_ia', $creationExercice['action']['type']);
        $this->assertSame(100000.0, $creationExercice['action']['valeurs']['total_debit']);

        $exercice = ExerciceComptable::create([
            'entreprise_id' => $this->entreprise->id,
            'user_id' => $this->user->id,
            'date_debut' => '2026-01-01',
            'date_fin' => '2026-12-31',
            'statut' => 'brouillon',
            'version' => 1,
        ]);

        $ouverture = $dispatch->invoke(
            $service,
            'ouvrir_exercice_comptable',
            ['exercice_reference' => '2026'],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($ouverture['succes'], $ouverture['erreur'] ?? '');
        $this->assertSame('ouverture_exercice_comptable_ia', $ouverture['action']['type']);
        $this->assertSame($exercice->id, $ouverture['action']['valeurs']['exercice_id']);

        $exercice->update(['statut' => 'ouvert']);
        $cloture = $dispatch->invoke(
            $service,
            'ouvrir_cloture_exercice',
            ['exercice_reference' => '2026'],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($cloture['succes'], $cloture['erreur'] ?? '');
        $this->assertSame('cloture_exercice_ia', $cloture['action']['type']);
        $this->assertTrue($cloture['action']['valeurs']['confirmation_requise']);
        $this->assertSame('ouvert', $exercice->fresh()->statut);
    }

    public function test_inventory_tools_open_then_finalize_only_valid_transitions(): void
    {
        $this->autoriser('inventaire.create', 'inventaire.valider');

        $entrepot = Entrepot::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Entrepot principal',
            'actif' => true,
        ]);
        $categorie = CategorieProduit::create([
            'entreprise_id' => $this->entreprise->id,
            'nom' => 'Boissons',
            'actif' => true,
        ]);

        $service = $this->app->make(AiChatService::class);
        $dispatch = new ReflectionMethod($service, 'dispatchTool');
        $dispatch->setAccessible(true);

        $ouverture = $dispatch->invoke(
            $service,
            'ouvrir_inventaire',
            ['entrepot_nom' => 'Entrepot principal', 'categorie_nom' => 'Boissons'],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($ouverture['succes'], $ouverture['erreur'] ?? '');
        $this->assertSame('ouverture_inventaire_ia', $ouverture['action']['type']);
        $this->assertSame($entrepot->id, $ouverture['action']['valeurs']['entrepot_id']);
        $this->assertSame($categorie->id, $ouverture['action']['valeurs']['categorie_id']);

        $inventaire = Inventaire::create([
            'entreprise_id' => $this->entreprise->id,
            'entrepot_id' => $entrepot->id,
            'categorie_id' => $categorie->id,
            'statut' => 'en_cours',
            'user_id' => $this->user->id,
        ]);

        $terminer = $dispatch->invoke(
            $service,
            'finaliser_inventaire',
            ['inventaire_reference' => (string) $inventaire->id, 'etape' => 'terminer'],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($terminer['succes'], $terminer['erreur'] ?? '');
        $this->assertSame('finalisation_inventaire_ia', $terminer['action']['type']);
        $this->assertSame('terminer', $terminer['action']['valeurs']['etape']);
        $this->assertFalse($terminer['action']['valeurs']['confirmation_requise']);

        $inventaire->update(['statut' => 'termine']);
        $valider = $dispatch->invoke(
            $service,
            'finaliser_inventaire',
            ['inventaire_reference' => (string) $inventaire->id, 'etape' => 'valider'],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertTrue($valider['succes'], $valider['erreur'] ?? '');
        $this->assertTrue($valider['action']['valeurs']['confirmation_requise']);

        $terminerTropTard = $dispatch->invoke(
            $service,
            'finaliser_inventaire',
            ['inventaire_reference' => (string) $inventaire->id, 'etape' => 'terminer'],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertFalse($terminerTropTard['succes']);

        $inventaire->update(['statut' => 'valide']);
        $annulerTropTard = $dispatch->invoke(
            $service,
            'finaliser_inventaire',
            ['inventaire_reference' => (string) $inventaire->id, 'etape' => 'annuler'],
            $this->entreprise->id,
            $this->user,
        );
        $this->assertFalse($annulerTropTard['succes']);
        $this->assertDatabaseCount('inventaires', 1);
    }
}
