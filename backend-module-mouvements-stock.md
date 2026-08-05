# Backend Laravel — Module Mouvements de Stock (Phase 3)

Contexte : suite du backend de gestion de stock. Auth, RBAC, configuration, audit, et module Produits/Entrepôts/Stocks (consultation) sont terminés. Ce module ajoute la capacité d'**écrire** sur le stock : entrées, sorties, transferts, ajustements.

Décisions actées (rappel) :
1. CMP (coût moyen pondéré) stocké **par ligne de `stocks`** (donc par produit/variante/entrepôt), recalculé à l'écriture
2. Stock négatif **autorisé par défaut**, configurable par entreprise, avec alerte plutôt que blocage
3. Mouvements **indépendants** des Achats/Ventes pour l'instant, avec clé de rattachement optionnelle prévue dès la migration
4. Chaque mouvement est traité comme un **delta appliqué de façon atomique côté serveur** (jamais une valeur absolue), pour supporter le offline multi-poste sans perte de données

---

## 1. Schéma de données

```
mouvements_stock
├── id
├── entreprise_id
├── produit_id
├── variante_id (nullable)
├── entrepot_id           — entrepôt concerné (pour entrée/sortie/ajustement)
├── entrepot_destination_id (nullable) — rempli uniquement si type = "transfert"
├── type                  — ENUM: 'entree', 'sortie', 'transfert', 'ajustement'
├── quantite               — toujours positive ; le sens est donné par "type"
├── prix_achat_unitaire (nullable) — renseigné sur les entrées, sert au calcul du CMP
├── cout_moyen_pondere_apres (nullable) — snapshot du CMP après ce mouvement (traçabilité historique)
├── motif (nullable)       — obligatoire pour "ajustement" (validation applicative)
├── source_type (nullable) — ex: "commande_achat", "commande_vente", "manuel" (défaut: "manuel")
├── source_id (nullable)   — id de l'entité liée si applicable
├── user_id                — qui a effectué le mouvement
├── created_at
└── (pas d'updated_at volontairement — un mouvement, une fois créé, n'est jamais modifié, seulement compensé par un mouvement inverse si erreur)
```

**Modification de la table `stocks` existante** (migration additive) :

```
stocks
├── ... (colonnes existantes)
└── cout_moyen_pondere (decimal, nullable, default 0)  — NOUVELLE COLONNE
```

**Modification de la table `configurations` existante** (migration additive) :

```
configurations
├── ... (colonnes existantes)
└── autoriser_stock_negatif (boolean, default true)  — NOUVELLE COLONNE
```

---

## 2. Migrations Laravel

**`add_cout_moyen_pondere_to_stocks_table.php`**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stocks', function (Blueprint $table) {
            $table->decimal('cout_moyen_pondere', 12, 2)->default(0)->after('quantite');
        });
    }

    public function down(): void
    {
        Schema::table('stocks', function (Blueprint $table) {
            $table->dropColumn('cout_moyen_pondere');
        });
    }
};
```

**`add_autoriser_stock_negatif_to_configurations_table.php`**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('configurations', function (Blueprint $table) {
            $table->boolean('autoriser_stock_negatif')->default(true)->after('seuil_alerte_stock_defaut');
        });
    }

    public function down(): void
    {
        Schema::table('configurations', function (Blueprint $table) {
            $table->dropColumn('autoriser_stock_negatif');
        });
    }
};
```

**`create_mouvements_stock_table.php`**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mouvements_stock', function (Blueprint $table) {
            $table->id();

            $table->foreignId('entreprise_id')->constrained('entreprises')->onDelete('cascade');
            $table->foreignId('produit_id')->constrained('produits')->onDelete('restrict');
            $table->foreignId('variante_id')->nullable()->constrained('variantes_produits')->onDelete('restrict');
            $table->foreignId('entrepot_id')->constrained('entrepots')->onDelete('restrict');
            $table->foreignId('entrepot_destination_id')->nullable()->constrained('entrepots')->onDelete('restrict');

            $table->enum('type', ['entree', 'sortie', 'transfert', 'ajustement']);
            $table->unsignedInteger('quantite');

            $table->decimal('prix_achat_unitaire', 12, 2)->nullable();
            $table->decimal('cout_moyen_pondere_apres', 12, 2)->nullable();

            $table->string('motif')->nullable();

            $table->string('source_type')->default('manuel');
            $table->unsignedBigInteger('source_id')->nullable();

            $table->foreignId('user_id')->constrained('users')->onDelete('restrict');

            $table->timestamp('created_at')->useCurrent();

            $table->index(['entreprise_id', 'produit_id', 'entrepot_id']);
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mouvements_stock');
    }
};
```

> ⚠️ Pas de `$table->timestamps()` classique ici : uniquement `created_at`, volontairement (voir §1 — un mouvement n'est jamais modifié après création).

---

## 3. Modèle Eloquent

**`app/Models/MouvementStock.php`**

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'entreprise_id', 'produit_id', 'variante_id', 'entrepot_id', 'entrepot_destination_id',
    'type', 'quantite', 'prix_achat_unitaire', 'cout_moyen_pondere_apres',
    'motif', 'source_type', 'source_id', 'user_id',
])]
class MouvementStock extends Model
{
    use HasFactory;

    public $timestamps = false; // uniquement created_at, géré manuellement

    protected function casts(): array
    {
        return [
            'quantite' => 'integer',
            'prix_achat_unitaire' => 'decimal:2',
            'cout_moyen_pondere_apres' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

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

    public function entrepotDestination(): BelongsTo
    {
        return $this->belongsTo(Entrepot::class, 'entrepot_destination_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
```

---

## 4. Service métier — logique centrale (important)

Toute la logique d'application d'un mouvement doit passer par **un seul service**, jamais dupliquée dans plusieurs controllers, pour garantir la cohérence des calculs (CMP, delta atomique, vérif stock négatif).

**`app/Services/MouvementStockService.php`** — squelette attendu :

```php
<?php

namespace App\Services;

use App\Models\MouvementStock;
use App\Models\Stock;
use Illuminate\Support\Facades\DB;

class MouvementStockService
{
    /**
     * Applique un mouvement de stock de façon atomique.
     * Toujours appelé dans une transaction DB.
     */
    public function appliquer(array $data): MouvementStock
    {
        return DB::transaction(function () use ($data) {

            $stock = $this->getOrCreateStockLine(
                $data['produit_id'],
                $data['variante_id'] ?? null,
                $data['entrepot_id']
            );

            // Verrouillage pessimiste pour éviter les conditions de course
            // entre deux mouvements simultanés sur la même ligne de stock
            $stock = Stock::where('id', $stock->id)->lockForUpdate()->first();

            $delta = $this->calculerDelta($data['type'], $data['quantite']);

            $nouvelleQuantite = $stock->quantite + $delta;

            $this->verifierStockNegatifAutorise($nouvelleQuantite, $data['entreprise_id']);

            // Recalcul du CMP uniquement sur les entrées avec prix renseigné
            $nouveauCMP = $stock->cout_moyen_pondere;
            if ($data['type'] === 'entree' && !empty($data['prix_achat_unitaire'])) {
                $nouveauCMP = $this->calculerCMP(
                    $stock->quantite,
                    $stock->cout_moyen_pondere,
                    $data['quantite'],
                    $data['prix_achat_unitaire']
                );
            }

            // Incrémentation atomique — jamais un SET quantite = valeur_absolue
            $stock->increment('quantite', $delta);
            $stock->update(['cout_moyen_pondere' => $nouveauCMP]);

            // Cas transfert : appliquer aussi l'entrée sur l'entrepôt destination
            if ($data['type'] === 'transfert') {
                $this->appliquerEntreeTransfert($data, $nouveauCMP);
            }

            return MouvementStock::create([
                ...$data,
                'cout_moyen_pondere_apres' => $nouveauCMP,
            ]);
        });
    }

    private function calculerDelta(string $type, int $quantite): int
    {
        return match ($type) {
            'entree' => $quantite,
            'sortie', 'transfert' => -$quantite,
            'ajustement' => $quantite, // le signe est déjà porté par la valeur pour l'ajustement (voir §5)
        };
    }

    private function calculerCMP(int $ancienneQte, float $ancienCMP, int $qteEntree, float $prixEntree): float
    {
        $nouvelleQte = $ancienneQte + $qteEntree;
        if ($nouvelleQte <= 0) {
            return $prixEntree;
        }
        return (($ancienCMP * $ancienneQte) + ($prixEntree * $qteEntree)) / $nouvelleQte;
    }

    private function verifierStockNegatifAutorise(int $nouvelleQuantite, int $entrepriseId): void
    {
        if ($nouvelleQuantite < 0) {
            $autorise = \App\Models\Configuration::where('entreprise_id', $entrepriseId)
                ->value('autoriser_stock_negatif');

            if (! $autorise) {
                throw new \App\Exceptions\StockNegatifNonAutoriseException();
            }
            // Sinon : on laisse passer, une alerte sera visible via l'endpoint stocks (est_en_alerte)
            // et l'action est de toute façon tracée dans mouvements_stock + journal d'activité
        }
    }

    private function getOrCreateStockLine(int $produitId, ?int $varianteId, int $entrepotId): Stock
    {
        return Stock::firstOrCreate(
            ['produit_id' => $produitId, 'variante_id' => $varianteId, 'entrepot_id' => $entrepotId],
            ['quantite' => 0, 'cout_moyen_pondere' => 0]
        );
    }

    private function appliquerEntreeTransfert(array $data, float $cmpOrigine): void
    {
        $stockDestination = $this->getOrCreateStockLine(
            $data['produit_id'],
            $data['variante_id'] ?? null,
            $data['entrepot_destination_id']
        );

        $stockDestination = Stock::where('id', $stockDestination->id)->lockForUpdate()->first();

        // Le CMP suit la marchandise transférée
        $nouveauCMP = $this->calculerCMP(
            $stockDestination->quantite,
            $stockDestination->cout_moyen_pondere,
            $data['quantite'],
            $cmpOrigine
        );

        $stockDestination->increment('quantite', $data['quantite']);
        $stockDestination->update(['cout_moyen_pondere' => $nouveauCMP]);
    }
}
```

> ⚠️ **`lockForUpdate()` est essentiel** : c'est ce qui garantit qu'en cas de synchronisation simultanée de plusieurs postes offline (plusieurs mouvements arrivant en rafale sur le même produit/entrepôt), les deltas s'appliquent bien les uns après les autres sans écraser un résultat intermédiaire.

---

## 5. Cas particulier : l'ajustement d'inventaire

Contrairement aux autres types, l'ajustement peut être **positif ou négatif** (correction d'un écart constaté). Deux approches possibles côté API :

**Approche retenue** : le frontend envoie toujours une `quantite` positive, plus un champ `sens` (`positif`/`negatif`), plutôt que de faire porter le signe sur `quantite` (garde la colonne `quantite` toujours positive en base, plus lisible pour les rapports/agrégations SQL type `SUM`).

```json
{
  "type": "ajustement",
  "produit_id": 12,
  "entrepot_id": 1,
  "quantite": 3,
  "sens": "negatif",
  "motif": "Casse constatée lors de l'inventaire du 22/07"
}
```

Adapter `calculerDelta()` dans le service en conséquence pour le cas `ajustement` (delta = `+quantite` ou `-quantite` selon `sens`).

**`motif` obligatoire uniquement pour `ajustement`** — à valider dans le `FormRequest` dédié (`required_if:type,ajustement`).

---

## 6. Endpoints à implémenter

### `POST /entreprise/mouvements-stock`

Point d'entrée **unique** pour tous les types de mouvements (entrée, sortie, transfert, ajustement) — un seul endpoint, le champ `type` détermine le comportement. Permet au frontend d'avoir un seul point d'intégration pour `sync_queue`.

- **Permissions requises** : `stock.create`

**Body — Entrée** :
```json
{
  "type": "entree",
  "produit_id": 12,
  "variante_id": null,
  "entrepot_id": 1,
  "quantite": 50,
  "prix_achat_unitaire": 12000,
  "motif": null
}
```

**Body — Sortie** :
```json
{
  "type": "sortie",
  "produit_id": 12,
  "entrepot_id": 1,
  "quantite": 10,
  "motif": "Vente comptoir"
}
```

**Body — Transfert** :
```json
{
  "type": "transfert",
  "produit_id": 12,
  "entrepot_id": 1,
  "entrepot_destination_id": 2,
  "quantite": 20
}
```

**Body — Ajustement** :
```json
{
  "type": "ajustement",
  "produit_id": 12,
  "entrepot_id": 1,
  "quantite": 3,
  "sens": "negatif",
  "motif": "Casse constatée lors de l'inventaire du 22/07"
}
```

**Réponse `201`** :
```json
{
  "message": "Mouvement de stock enregistré.",
  "data": {
    "id": 501,
    "type": "entree",
    "produit_id": 12,
    "entrepot_id": 1,
    "quantite": 50,
    "cout_moyen_pondere_apres": "11800.00",
    "created_at": "2026-07-28T10:00:00Z"
  }
}
```

**Erreurs spécifiques** :

| Code | Cas |
|---|---|
| `422` | Stock négatif refusé (`autoriser_stock_negatif = false` et le mouvement ferait passer sous 0) |
| `422` | `motif` manquant pour un `ajustement` |
| `422` | `entrepot_destination_id` manquant ou identique à `entrepot_id` pour un `transfert` |
| `403` | Produit avec `a_variantes = true` mais `variante_id` non fourni |

### `GET /entreprise/mouvements-stock`

Historique paginé, filtrable — pour l'écran de traçabilité.

- **Permissions requises** : `stock.view`
- **Filtres optionnels** : `produit_id`, `entrepot_id`, `type`, `date_debut`, `date_fin`, `user_id`

### `GET /entreprise/mouvements-stock/{id}`

Détail d'un mouvement.

- **Permissions requises** : `stock.view`

> ℹ️ **Pas de `PUT`/`DELETE`** sur ce module, volontairement (cohérent avec §1 — immuabilité). Pour corriger une erreur, on crée un **nouveau mouvement inverse** (ex: un ajustement compensatoire), jamais une modification rétroactive. C'est essentiel pour la fiabilité de l'audit et du calcul du CMP (qui dépend de l'ordre chronologique réel des mouvements).

---

## 7. Permissions à ajouter au seeder

```php
['code' => 'stock.create', 'nom' => 'Enregistrer un mouvement de stock', 'module' => 'stock'],
```

> `stock.view` existe déjà (phase 2). Assigner `stock.create` au moins au rôle `magasinier` dans `RoleSeeder`.

---

## 8. Impact sur `GET /entreprise/sync-status`

Ajouter `mouvements_stock` à la réponse :

```json
"mouvements_stock": { "updated_at": "2026-07-28T10:00:00Z", "count": 501 }
```

> Comme pour les autres modules : c'est le seul endroit à toucher côté backend pour que le frontend détecte qu'il doit synchroniser les nouveaux mouvements.

**Point spécifique à ce module** : `stocks` (déjà dans `sync-status` depuis la phase 2) doit continuer d'être synchronisé **après** `mouvements_stock`, puisque c'est l'effet (la quantité résultante), alors que `mouvements_stock` est la cause (l'historique). Le frontend doit retélécharger les deux à chaque fois que l'un des deux a changé, pour rester cohérent.

---

## 9. Ce qui reste hors scope pour cette phase

- Modules Achats/Ventes (utiliseront `source_type`/`source_id` une fois créés)
- Génération de rapports de valorisation de stock (basés sur `cout_moyen_pondere`)
- Interface de résolution de conflits en cas d'erreur de sync (le frontend gère l'affichage, le backend renvoie juste les erreurs `422` par mouvement en échec)
