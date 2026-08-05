# Backend Laravel — Module Produits & Stock (Phase 2)

Contexte : suite du backend de gestion de stock. Auth, RBAC, configuration entreprise et journal d'activité sont terminés. Ce document couvre le premier module métier : **Produits**, avec ses dépendances directes (**Catégories**, **Entrepôts**, **Variantes**, **Stocks**).

Convention : même architecture que la phase 1 — scoping automatique par `entreprise_id` (middleware `scope.entreprise`), permissions RBAC par action (middleware `permission:{code}`), audit automatique via le trait `Auditable` déjà en place.

---

## 0. Décisions actées

- Un produit a **une seule catégorie obligatoire** (`categorie_id`, pas de many-to-many)
- Les **variantes** sont prises en compte dès cette phase (taille, couleur, etc.)
- Le **code-barres est saisi manuellement**, pas généré automatiquement
- La **photo produit** est stockée sur le serveur via `Storage` (disque local, pas de cloud pour l'instant)
- La notion d'**entrepôt** est intégrée dès maintenant : le stock n'est jamais une propriété directe du produit, toujours relative à un entrepôt (table pivot `stocks`)
- À l'inscription (`register`), un entrepôt par défaut (`est_principal = true`) est créé automatiquement pour l'entreprise — l'UI peut le garder invisible tant qu'il n'y en a qu'un seul

---

## 1. Schéma de données

```
entrepots
├── id
├── entreprise_id
├── nom
├── adresse
├── est_principal (boolean)
├── actif (boolean)
└── timestamps

categories_produits
├── id
├── entreprise_id
├── nom
├── description
├── actif (boolean)
└── timestamps

produits
├── id
├── entreprise_id
├── categorie_id
├── nom
├── description
├── code_barre (nullable, saisi manuellement)
├── unite_mesure (ex: "pièce", "kg", "litre")
├── prix_achat (decimal)
├── prix_vente (decimal)
├── photo (path Storage, nullable)
├── a_variantes (boolean) — indique si ce produit se gère via variantes ou directement
├── seuil_alerte_stock (nullable — si null, on utilise configurations.seuil_alerte_stock_defaut)
├── actif (boolean)
└── timestamps

variantes_produits
├── id
├── produit_id
├── nom (ex: "Rouge - M")
├── code_barre (nullable, propre à la variante)
├── attributs (JSON — ex: {"couleur": "Rouge", "taille": "M"})
├── prix_achat (nullable — sinon hérite du produit parent)
├── prix_vente (nullable — sinon hérite du produit parent)
├── actif (boolean)
└── timestamps

stocks
├── id
├── produit_id
├── variante_id (nullable — rempli seulement si le produit a des variantes)
├── entrepot_id
├── quantite (integer, default 0)
├── seuil_alerte (nullable — surcharge le seuil du produit pour cet entrepôt spécifique)
└── timestamps
```

**Règles de cohérence à connaître avant de coder**
- Si `produits.a_variantes = true` → les mouvements de stock et la table `stocks` doivent obligatoirement référencer une `variante_id`, jamais directement le produit
- Si `produits.a_variantes = false` → `stocks.variante_id` reste toujours `null`, on raisonne uniquement au niveau produit
- Un couple (`produit_id`, `variante_id`, `entrepot_id`) doit être **unique** dans `stocks` (pas deux lignes de stock pour le même produit dans le même entrepôt)
- `prix_achat`/`prix_vente` sur `variantes_produits` sont **optionnels** : si non renseignés, on utilise ceux du produit parent (permet un produit avec variantes de même prix, ou des prix différents par variante si besoin)

---

## 2. Migrations Laravel

**`create_entrepots_table.php`**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entrepots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->onDelete('cascade');
            $table->string('nom');
            $table->string('adresse')->nullable();
            $table->boolean('est_principal')->default(false);
            $table->boolean('actif')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entrepots');
    }
};
```

**`create_categories_produits_table.php`**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories_produits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->onDelete('cascade');
            $table->string('nom');
            $table->text('description')->nullable();
            $table->boolean('actif')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categories_produits');
    }
};
```

**`create_produits_table.php`**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('produits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->onDelete('cascade');
            $table->foreignId('categorie_id')->constrained('categories_produits')->onDelete('restrict');

            $table->string('nom');
            $table->text('description')->nullable();
            $table->string('code_barre')->nullable();
            $table->string('unite_mesure')->default('pièce');

            $table->decimal('prix_achat', 12, 2)->default(0);
            $table->decimal('prix_vente', 12, 2)->default(0);

            $table->string('photo')->nullable();
            $table->boolean('a_variantes')->default(false);
            $table->unsignedInteger('seuil_alerte_stock')->nullable();

            $table->boolean('actif')->default(true);
            $table->timestamps();

            // code-barres unique par entreprise (pas globalement, deux entreprises peuvent avoir le même)
            $table->unique(['entreprise_id', 'code_barre']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('produits');
    }
};
```

**`create_variantes_produits_table.php`**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('variantes_produits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('produit_id')->constrained('produits')->onDelete('cascade');

            $table->string('nom'); // ex: "Rouge - M"
            $table->string('code_barre')->nullable();
            $table->json('attributs')->nullable(); // ex: {"couleur": "Rouge", "taille": "M"}

            $table->decimal('prix_achat', 12, 2)->nullable();
            $table->decimal('prix_vente', 12, 2)->nullable();

            $table->boolean('actif')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('variantes_produits');
    }
};
```

**`create_stocks_table.php`**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('produit_id')->constrained('produits')->onDelete('cascade');
            $table->foreignId('variante_id')->nullable()->constrained('variantes_produits')->onDelete('cascade');
            $table->foreignId('entrepot_id')->constrained('entrepots')->onDelete('cascade');

            $table->integer('quantite')->default(0);
            $table->unsignedInteger('seuil_alerte')->nullable();

            $table->timestamps();

            $table->unique(['produit_id', 'variante_id', 'entrepot_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stocks');
    }
};
```

> ⚠️ **Ordre d'exécution** : `entrepots` et `categories_produits` avant `produits`, puis `variantes_produits`, puis `stocks` en dernier (dépend des trois précédentes).

---

## 3. Modèles Eloquent

**`app/Models/Entrepot.php`**
```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['entreprise_id', 'nom', 'adresse', 'est_principal', 'actif'])]
class Entrepot extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return ['est_principal' => 'boolean', 'actif' => 'boolean'];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(Stock::class);
    }
}
```

**`app/Models/CategorieProduit.php`**
```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['entreprise_id', 'nom', 'description', 'actif'])]
class CategorieProduit extends Model
{
    use HasFactory;

    protected $table = 'categories_produits';

    protected function casts(): array
    {
        return ['actif' => 'boolean'];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function produits(): HasMany
    {
        return $this->hasMany(Produit::class, 'categorie_id');
    }
}
```

**`app/Models/Produit.php`**
```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'entreprise_id', 'categorie_id', 'nom', 'description', 'code_barre',
    'unite_mesure', 'prix_achat', 'prix_vente', 'photo', 'a_variantes',
    'seuil_alerte_stock', 'actif',
])]
class Produit extends Model
{
    use HasFactory;
    // use Auditable; // déjà en place — brancher ici comme sur les autres modèles

    protected function casts(): array
    {
        return [
            'prix_achat' => 'decimal:2',
            'prix_vente' => 'decimal:2',
            'a_variantes' => 'boolean',
            'actif' => 'boolean',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function categorie(): BelongsTo
    {
        return $this->belongsTo(CategorieProduit::class, 'categorie_id');
    }

    public function variantes(): HasMany
    {
        return $this->hasMany(VarianteProduit::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(Stock::class);
    }

    /**
     * Quantité totale tous entrepôts confondus (somme).
     */
    public function quantiteTotale(): int
    {
        return $this->stocks()->sum('quantite');
    }
}
```

**`app/Models/VarianteProduit.php`**
```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['produit_id', 'nom', 'code_barre', 'attributs', 'prix_achat', 'prix_vente', 'actif'])]
class VarianteProduit extends Model
{
    use HasFactory;

    protected $table = 'variantes_produits';

    protected function casts(): array
    {
        return [
            'attributs' => 'array',
            'prix_achat' => 'decimal:2',
            'prix_vente' => 'decimal:2',
            'actif' => 'boolean',
        ];
    }

    public function produit(): BelongsTo
    {
        return $this->belongsTo(Produit::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(Stock::class, 'variante_id');
    }

    public function prixAchatEffectif(): float
    {
        return $this->prix_achat ?? $this->produit->prix_achat;
    }

    public function prixVenteEffectif(): float
    {
        return $this->prix_vente ?? $this->produit->prix_vente;
    }
}
```

**`app/Models/Stock.php`**
```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['produit_id', 'variante_id', 'entrepot_id', 'quantite', 'seuil_alerte'])]
class Stock extends Model
{
    use HasFactory;

    public function produit(): BelongsTo
    {
        return $this->belongsTo(Produit::class);
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(VarianteProduit::class, 'variante_id');
    }

    public function entrepot(): BelongsTo
    {
        return $this->belongsTo(Entrepot::class);
    }

    public function estEnAlerte(): bool
    {
        $seuil = $this->seuil_alerte
            ?? $this->produit->seuil_alerte_stock
            ?? $this->produit->entreprise->configuration->seuil_alerte_stock_defaut;

        return $this->quantite <= $seuil;
    }
}
```

---

## 4. Endpoints à implémenter

### Entrepôts (`/entreprise/entrepots`)

| Méthode | Endpoint | Permission | Description |
|---|---|---|---|
| `GET` | `/entreprise/entrepots` | `entrepot.view` | Liste des entrepôts de l'entreprise |
| `POST` | `/entreprise/entrepots` | `entrepot.manage` | Créer un entrepôt |
| `GET` | `/entreprise/entrepots/{id}` | `entrepot.view` | Détail |
| `PUT` | `/entreprise/entrepots/{id}` | `entrepot.manage` | Modifier |
| `DELETE` | `/entreprise/entrepots/{id}` | `entrepot.manage` | Désactiver (`actif = false`) |

**Règles métier**
- Impossible de désactiver l'entrepôt marqué `est_principal = true` s'il est le seul actif
- Impossible de désactiver un entrepôt qui contient encore du stock (`quantite > 0` sur au moins une ligne `stocks`) — forcer un transfert ou un ajustement avant

### Catégories (`/entreprise/categories-produits`)

| Méthode | Endpoint | Permission | Description |
|---|---|---|---|
| `GET` | `/entreprise/categories-produits` | `produit.view` | Liste |
| `POST` | `/entreprise/categories-produits` | `produit.manage` | Créer |
| `GET` | `/entreprise/categories-produits/{id}` | `produit.view` | Détail |
| `PUT` | `/entreprise/categories-produits/{id}` | `produit.manage` | Modifier |
| `DELETE` | `/entreprise/categories-produits/{id}` | `produit.manage` | Désactiver |

**Règle métier** : impossible de supprimer/désactiver une catégorie encore utilisée par des produits actifs (cohérent avec `onDelete('restrict')` en base).

### Produits (`/entreprise/produits`)

| Méthode | Endpoint | Permission | Description |
|---|---|---|---|
| `GET` | `/entreprise/produits` | `produit.view` | Liste paginée, avec filtres (catégorie, actif, recherche par nom/code-barres) |
| `POST` | `/entreprise/produits` | `produit.create` | Créer un produit |
| `GET` | `/entreprise/produits/{id}` | `produit.view` | Détail (avec `categorie`, `variantes`, `stocks.entrepot`) |
| `PUT` | `/entreprise/produits/{id}` | `produit.update` | Modifier |
| `DELETE` | `/entreprise/produits/{id}` | `produit.delete` | Désactiver |
| `POST` | `/entreprise/produits/{id}/photo` | `produit.update` | Upload/remplacement de la photo (multipart, via `Storage`) |

**Body `POST /entreprise/produits` (exemple sans variantes) :**
```json
{
  "categorie_id": 3,
  "nom": "Riz parfumé 25kg",
  "description": "Sac de riz parfumé",
  "code_barre": "6001234567890",
  "unite_mesure": "sac",
  "prix_achat": 12000,
  "prix_vente": 14000,
  "a_variantes": false,
  "seuil_alerte_stock": 15
}
```

**Body avec variantes :**
```json
{
  "categorie_id": 5,
  "nom": "T-shirt col rond",
  "a_variantes": true,
  "prix_achat": 2500,
  "prix_vente": 4000,
  "variantes": [
    { "nom": "Rouge - M", "attributs": { "couleur": "Rouge", "taille": "M" }, "code_barre": "600111" },
    { "nom": "Bleu - L", "attributs": { "couleur": "Bleu", "taille": "L" }, "code_barre": "600112" }
  ]
}
```

**Règles de validation importantes**
- `categorie_id` doit appartenir à la même entreprise que l'utilisateur connecté
- `code_barre` unique par entreprise (pas globalement) — voir contrainte migration
- Si `a_variantes = true` → au moins une variante doit être fournie à la création
- Si `a_variantes = false` → le tableau `variantes` doit être vide ou absent

### Variantes (`/entreprise/produits/{produit_id}/variantes`)

| Méthode | Endpoint | Permission | Description |
|---|---|---|---|
| `GET` | `/entreprise/produits/{produit_id}/variantes` | `produit.view` | Liste des variantes d'un produit |
| `POST` | `/entreprise/produits/{produit_id}/variantes` | `produit.update` | Ajouter une variante |
| `PUT` | `/entreprise/produits/{produit_id}/variantes/{id}` | `produit.update` | Modifier une variante |
| `DELETE` | `/entreprise/produits/{produit_id}/variantes/{id}` | `produit.update` | Désactiver une variante |

### Stocks (`/entreprise/stocks`) — consultation uniquement à ce stade

> Les **mouvements** de stock (entrées/sorties/transferts) sont un module à part entière, à traiter juste après celui-ci. Pour l'instant, uniquement la consultation.

| Méthode | Endpoint | Permission | Description |
|---|---|---|---|
| `GET` | `/entreprise/stocks` | `stock.view` | Vue d'ensemble : quantité par produit/variante/entrepôt |
| `GET` | `/entreprise/stocks?entrepot_id=X` | `stock.view` | Filtré par entrepôt |
| `GET` | `/entreprise/stocks?en_alerte=true` | `stock.view` | Uniquement les lignes sous le seuil d'alerte |

---

## 5. Permissions à ajouter au seeder existant

À ajouter dans `PermissionSeeder` (et à assigner aux rôles pertinents dans `RoleSeeder`, notamment `magasinier` et `vendeur`) :

```php
// Entrepôts
['code' => 'entrepot.view', 'nom' => 'Voir les entrepôts', 'module' => 'entrepot'],
['code' => 'entrepot.manage', 'nom' => 'Gérer les entrepôts', 'module' => 'entrepot'],

// Produits
['code' => 'produit.view', 'nom' => 'Voir les produits', 'module' => 'produit'],
['code' => 'produit.create', 'nom' => 'Créer un produit', 'module' => 'produit'],
['code' => 'produit.update', 'nom' => 'Modifier un produit', 'module' => 'produit'],
['code' => 'produit.delete', 'nom' => 'Supprimer/désactiver un produit', 'module' => 'produit'],
['code' => 'produit.manage', 'nom' => 'Gérer les catégories produits', 'module' => 'produit'],

// Stock (consultation uniquement pour cette phase)
['code' => 'stock.view', 'nom' => 'Voir le stock', 'module' => 'stock'],
```

> Note : `produit.view` existait déjà dans le seeder de la phase 1 — ne pas le dupliquer, juste vérifier qu'il couvre bien ce module.

---

## 6. Création automatique de l'entrepôt principal

À intégrer dans le `RegisterController` existant, **dans la même transaction atomique** que la création de l'entreprise/config/rôle admin/user :

```php
Entrepot::create([
    'entreprise_id' => $entreprise->id,
    'nom' => 'Entrepôt principal',
    'est_principal' => true,
    'actif' => true,
]);
```

---

## 7. Photo produit — gestion via `Storage`

- Disque recommandé pour démarrer : `local` (ou `public` si vous voulez servir les images directement via une URL)
- Chemin suggéré : `storage/app/public/produits/{entreprise_id}/{produit_id}.{ext}`
- Ne pas oublier `php artisan storage:link` pour exposer le dossier `public` en local
- Valider le type MIME et la taille max à l'upload (ex: `image/jpeg,image/png`, max 2 Mo) dans le `FormRequest` dédié
- La réponse API doit renvoyer une **URL complète et utilisable** (pas juste un chemin relatif) pour que le frontend puisse afficher l'image directement

---

## 8. Impact sur `GET /entreprise/sync-status`

Ce module ajoute des entités à synchroniser. Étendre la réponse de `sync-status` avec :

```json
{
  "data": {
    "...": "... (existant)",
    "entrepots": { "updated_at": "...", "count": 2 },
    "categories_produits": { "updated_at": "...", "count": 8 },
    "produits": { "updated_at": "...", "count": 143 },
    "stocks": { "updated_at": "...", "count": 210 }
  }
}
```

> Rappel (déjà noté dans la doc frontend) : c'est le seul endroit à toucher côté backend pour que le frontend détecte automatiquement qu'il doit resynchroniser ces nouvelles entités.

---