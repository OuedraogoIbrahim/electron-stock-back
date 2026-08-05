# Frontend — Module Mouvements de Stock (Phase 3)

Contexte : ce document décrit les **3 endpoints** ajoutés côté backend pour les mouvements de stock. Le frontend doit les intégrer pour permettre la saisie (entrée, sortie, transfert, ajustement) et la consultation de l'historique.

URL de base : `http://localhost:8000/api`  
Auth : header `Authorization: Bearer {token}` requis sur tous les endpoints.

---

## 1. `POST /entreprise/mouvements-stock`

**Permission requise** : `stock.create`

Point d'entrée **unique** pour tous les types de mouvements. Le champ `type` détermine le comportement. Idéal pour une `sync_queue` offline : un seul endpoint à cibler.

### Cas 1 — Entrée de stock

```json
// Request body
{
  "type": "entree",
  "produit_id": 12,
  "variante_id": null,
  "entrepot_id": 1,
  "quantite": 50,
  "prix_achat_unitaire": 12000
}
```

```json
// Response 201
{
  "message": "Mouvement de stock enregistré.",
  "data": {
    "id": 501,
    "type": "entree",
    "produit_id": 12,
    "variante_id": null,
    "entrepot_id": 1,
    "entrepot_destination_id": null,
    "quantite": 50,
    "prix_achat_unitaire": "12000.00",
    "cout_moyen_pondere_apres": "11800.00",
    "motif": null,
    "source_type": "manuel",
    "user_id": 3,
    "created_at": "2026-07-28T21:00:00+00:00"
  }
}
```

---

### Cas 2 — Sortie de stock

```json
// Request body
{
  "type": "sortie",
  "produit_id": 12,
  "entrepot_id": 1,
  "quantite": 10,
  "motif": "Vente comptoir"
}
```

```json
// Response 201
{
  "message": "Mouvement de stock enregistré.",
  "data": {
    "id": 502,
    "type": "sortie",
    "produit_id": 12,
    "variante_id": null,
    "entrepot_id": 1,
    "entrepot_destination_id": null,
    "quantite": 10,
    "prix_achat_unitaire": null,
    "cout_moyen_pondere_apres": "11800.00",
    "motif": "Vente comptoir",
    "source_type": "manuel",
    "user_id": 3,
    "created_at": "2026-07-28T21:05:00+00:00"
  }
}
```

---

### Cas 3 — Transfert entre entrepôts

```json
// Request body
{
  "type": "transfert",
  "produit_id": 12,
  "entrepot_id": 1,
  "entrepot_destination_id": 2,
  "quantite": 20
}
```

> Le backend applique automatiquement la **sortie** sur l'entrepôt source et **l'entrée** sur l'entrepôt destination, dans une seule transaction atomique. Le CMP suit la marchandise.

---

### Cas 4 — Ajustement d'inventaire

```json
// Request body
{
  "type": "ajustement",
  "produit_id": 12,
  "entrepot_id": 1,
  "quantite": 3,
  "sens": "negatif",
  "motif": "Casse constatée lors de l'inventaire du 28/07"
}
```

> `sens` : `"positif"` ou `"negatif"`. La quantité est **toujours positive** — le sens détermine si on ajoute ou retire.  
> `motif` : **obligatoire** pour les ajustements.

---

### Erreurs spécifiques à gérer côté frontend

| Code | `error` | Message | Affichage recommandé |
|---|---|---|---|
| `422` | `stock_negatif_non_autorise` | Ce mouvement entraînerait un stock négatif… | Toast d'erreur bloquant |
| `422` | Validation Laravel | `motif` manquant sur ajustement | Afficher sur le champ `motif` |
| `422` | Validation Laravel | `entrepot_destination_id` manquant / identique | Afficher sur le champ destination |
| `422` | Validation Laravel | `variante_id` requis si `a_variantes = true` | Afficher sur le champ variante |
| `403` | — | Action non autorisée | Masquer le bouton si pas `stock.create` |

---

## 2. `GET /entreprise/mouvements-stock`

**Permission requise** : `stock.view`

Historique paginé de tous les mouvements de l'entreprise. Affichage chronologique décroissant.

### Filtres disponibles (query params)

| Param | Type | Description |
|---|---|---|
| `produit_id` | integer | Filtrer par produit |
| `entrepot_id` | integer | Filtrer par entrepôt source **ou** destination |
| `type` | string | `entree` \| `sortie` \| `transfert` \| `ajustement` |
| `user_id` | integer | Filtrer par utilisateur ayant effectué le mouvement |
| `date_debut` | date (`Y-m-d`) | Borne début (inclusive) |
| `date_fin` | date (`Y-m-d`) | Borne fin (inclusive, jusqu'à 23:59:59) |

### Exemple de requête

```
GET /api/entreprise/mouvements-stock?produit_id=12&type=entree&date_debut=2026-07-01
```

### Réponse (structure Laravel Paginator)

```json
{
  "current_page": 1,
  "data": [
    {
      "id": 501,
      "entreprise_id": 1,
      "produit_id": 12,
      "variante_id": null,
      "entrepot_id": 1,
      "entrepot_destination_id": null,
      "type": "entree",
      "quantite": 50,
      "prix_achat_unitaire": "12000.00",
      "cout_moyen_pondere_apres": "11800.00",
      "motif": null,
      "source_type": "manuel",
      "source_id": null,
      "user_id": 3,
      "created_at": "2026-07-28T21:00:00.000000Z",
      "produit": { "id": 12, "nom": "Ciment CPA 42.5", "code_barre": "620001234" },
      "variante": null,
      "entrepot": { "id": 1, "nom": "Dépôt Central" },
      "entrepot_destination": null,
      "user": { "id": 3, "name": "Moussa Traoré" }
    }
  ],
  "first_page_url": "http://localhost:8000/api/entreprise/mouvements-stock?page=1",
  "last_page": 5,
  "per_page": 20,
  "total": 87,
  "next_page_url": "http://localhost:8000/api/entreprise/mouvements-stock?page=2",
  "prev_page_url": null
}
```

---

## 3. `GET /entreprise/mouvements-stock/{id}`

**Permission requise** : `stock.view`

Détail complet d'un mouvement (avec entrepôt ville, variante, etc.).

### Exemple de requête

```
GET /api/entreprise/mouvements-stock/501
```

### Réponse 200

```json
{
  "data": {
    "id": 501,
    "entreprise_id": 1,
    "produit_id": 12,
    "variante_id": null,
    "entrepot_id": 1,
    "entrepot_destination_id": null,
    "type": "entree",
    "quantite": 50,
    "prix_achat_unitaire": "12000.00",
    "cout_moyen_pondere_apres": "11800.00",
    "motif": null,
    "source_type": "manuel",
    "source_id": null,
    "user_id": 3,
    "created_at": "2026-07-28T21:00:00.000000Z",
    "produit": { "id": 12, "nom": "Ciment CPA 42.5", "code_barre": "620001234", "a_variantes": false },
    "variante": null,
    "entrepot": { "id": 1, "nom": "Dépôt Central", "ville": "Ouagadougou" },
    "entrepot_destination": null,
    "user": { "id": 3, "name": "Moussa Traoré" }
  }
}
```

### Erreur 404

```json
{
  "message": "No query results for model [App\\Models\\MouvementStock] 999"
}
```

---

## 4. Mise à jour de `GET /entreprise/sync-status`

Le endpoint de synchronisation retourne maintenant `mouvements_stock`. Le frontend doit **d'abord synchroniser `mouvements_stock`** avant de synchroniser `stocks` (les mouvements sont la cause, le stock est l'effet).

```json
{
  "data": {
    "...autres clés...",
    "mouvements_stock": {
      "updated_at": "2026-07-28T21:00:00+00:00",
      "count": 501
    },
    "stocks": {
      "updated_at": "2026-07-28T21:00:00+00:00",
      "count": 48
    }
  }
}
```

> ⚠️ `mouvements_stock.updated_at` est basé sur `created_at` du dernier mouvement (pas d'`updated_at` — les mouvements sont **immuables**). Pour corriger une erreur, on crée un **nouveau mouvement inverse**, jamais de modification.

---

## 5. Règles UX à respecter

- **Pas de `PUT`/`DELETE`** sur les mouvements — ces boutons ne doivent pas exister dans l'UI.
- Pour corriger une erreur : proposer un **mouvement inverse** (ajustement compensatoire).
- Le champ `cout_moyen_pondere_apres` est un **snapshot historique** — ne pas l'afficher comme "le CMP actuel", mais comme "le CMP au moment de ce mouvement".
- Un stock en alerte (quantité ≤ seuil) continue d'être visible via `GET /entreprise/stocks` — le champ `est_en_alerte` est calculé côté backend.
- Le champ `source_type` / `source_id` sera utilisé dans les phases futures (Achats, Ventes). Pour l'instant, le frontend peut l'envoyer comme `"source_type": "manuel"` ou l'omettre (valeur par défaut).
