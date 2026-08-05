# Backend Laravel — Fonctionnalités à implémenter (Phase 1)

Contexte : application de gestion de stock, backend Laravel API, architecture multi-tenant via `entreprise_id`. Deux espaces distincts : `SuperAdmin` (gestion globale de la plateforme) et `Entreprise` (espace client). Ce document couvre uniquement ce qui est actuellement modélisé en base de données (config, auth, RBAC).

Stack : Laravel, SQLite (dev) / à confirmer pour prod, structure de controllers par module (`Entreprise/Authentification/...`, `Entreprise/Produit/...`).

---

## 1. Configuration entreprise (`Entreprise/Configuration`)

Table : `configurations` (relation 1-1 avec `entreprises`).

- [ ] `GET /entreprise/configuration` — récupérer la configuration de l'entreprise connectée
- [ ] `PUT /entreprise/configuration` — mettre à jour la configuration (réservé au rôle admin / permission `configuration.manage`)
  - Champs modifiables : `mode_authentification_hors_ligne`, `duree_tolerance_token_expire_heures`, `devise_defaut`, `format_date`, `seuil_alerte_stock_defaut`, `methode_valorisation_stock`
  - Validation : `mode_authentification_hors_ligne` ∈ `[souple, stricte]`, `methode_valorisation_stock` ∈ `[FIFO, LIFO, CMP]`
- [ ] Créer automatiquement une `Configuration` par défaut à la création d'une `Entreprise` (via `Observer` ou directement dans le service de création d'entreprise côté SuperAdmin)

---

## 2. Authentification (`Entreprise/Authentification`)

Connexion par **email OU téléphone** + mot de passe.

- [ ] `POST /entreprise/login`
  - Input : `identifiant` (email ou téléphone), `password`
  - Recherche via `User::findForAuth($identifiant)`
  - Vérifier `Hash::check()`
  - Vérifier `actif = true` sinon 403 "Compte désactivé"
  - Générer token (access + refresh — cf. décision technique JWT/Sanctum à valider)
  - Mettre à jour `dernier_login_at`, `dernier_login_ip`
  - Retourner `user` (avec `role.permissions` et `entreprise` chargés) + `token`
  - **Logger l'action dans le journal d'activité** (succès et échec — voir section 5)
- [ ] `POST /entreprise/logout`
  - Invalider le token courant
  - Logger l'action
- [ ] `POST /entreprise/refresh`
  - Renouveler l'access token via le refresh token
- [ ] `GET /entreprise/me`
  - Retourner les infos de l'utilisateur connecté + son rôle + ses permissions

### Règles métier à respecter
- Un compte désactivé ne peut pas se connecter, même avec les bons identifiants
- Email et téléphone sont uniques globalement (tous entreprises confondues) — nécessaire pour retrouver l'utilisateur sans connaître son entreprise au moment du login
- Au moins un des deux (email ou téléphone) doit être renseigné (contrainte déjà en base)

---

## 3. Gestion des utilisateurs (`Entreprise/Utilisateur`)

Table : `users`. CRUD scoping automatique à l'entreprise connectée (middleware `scope.entreprise`).

- [ ] `GET /entreprise/utilisateurs` — liste paginée des utilisateurs de l'entreprise
- [ ] `POST /entreprise/utilisateurs` — créer un utilisateur (permission `user.manage`)
  - Champs : `nom`, `prenom`, `email` (nullable), `telephone` (nullable), `password`, `role_id`
  - Validation : email OU téléphone requis, unicité globale sur les deux
  - Hash automatique du mot de passe
  - Forcer `entreprise_id` = entreprise de l'utilisateur connecté (ne jamais le laisser passer en input)
- [ ] `GET /entreprise/utilisateurs/{id}` — détail d'un utilisateur
- [ ] `PUT /entreprise/utilisateurs/{id}` — modifier un utilisateur (permission `user.manage`)
  - Ne pas permettre de changer `entreprise_id`
  - Mot de passe : optionnel à la modification (ne hasher que si fourni)
- [ ] `DELETE /entreprise/utilisateurs/{id}` — désactiver ou supprimer un utilisateur
  - Recommandé : soft delete ou passage `actif = false` plutôt que suppression physique (cohérence avec le journal d'activité et l'historique des actions déjà réalisées par cet utilisateur)
- [ ] Empêcher un utilisateur de se désactiver lui-même
- [ ] Empêcher la suppression du dernier compte admin actif de l'entreprise

---

## 4. Rôles et permissions RBAC (`Entreprise/Role`)

Tables : `roles`, `permissions`, `role_permissions`.

- [ ] `GET /entreprise/roles` — liste des rôles disponibles pour l'entreprise (rôles système + rôles personnalisés de l'entreprise)
- [ ] `POST /entreprise/roles` — créer un rôle personnalisé (permission `user.manage`)
  - `entreprise_id` = entreprise connectée, `est_systeme` = false
  - Input : `nom`, `slug`, `description`, `permissions` (tableau de codes ou d'IDs)
- [ ] `GET /entreprise/roles/{id}` — détail d'un rôle avec ses permissions
- [ ] `PUT /entreprise/roles/{id}` — modifier un rôle personnalisé
  - Interdire la modification si `est_systeme = true`
  - Sync des permissions via `$role->permissions()->sync(...)`
- [ ] `DELETE /entreprise/roles/{id}` — supprimer un rôle personnalisé
  - Interdire si `est_systeme = true`
  - Interdire si des utilisateurs sont encore rattachés à ce rôle (cohérent avec `onDelete('restrict')` en base)
- [ ] `GET /entreprise/permissions` — liste de toutes les permissions disponibles (pour construire l'UI de création/édition de rôle)

### Middleware à créer
- [ ] `scope.entreprise` — filtre automatique de toutes les requêtes par `entreprise_id` de l'utilisateur connecté (sécurité multi-tenant)
- [ ] `permission:{code}` — middleware paramétrable vérifiant que l'utilisateur connecté a la permission requise avant d'exécuter l'action (ex: `permission:stock.create`)

---

## 5. Journal d'activité / Audit log (`Entreprise/Audit`)

Table à créer (non encore modélisée) : `journal_activites` (ou `audit_logs`).

- [ ] Migration de la table (colonnes prévues : `id`, `entreprise_id`, `user_id`, `action`, `entite_type`, `entite_id`, `valeurs_avant` JSON, `valeurs_apres` JSON, `ip_adresse`, `statut`, `created_at`)
- [ ] Modèle `JournalActivite` (lecture seule, pas de `update`/`delete` exposés)
- [ ] Service ou Trait `Auditable` réutilisable pour logger automatiquement les actions CRUD sur les modèles concernés (produits, stock, utilisateurs, rôles...)
- [ ] Logger spécifiquement : connexions réussies/échouées, déconnexions, création/modification/suppression d'utilisateurs, changement de rôle, modification de la configuration
- [ ] `GET /entreprise/audit` — consultation paginée et filtrable (par utilisateur, par type d'action, par date, par entité) — permission `audit.view`

---

## 6. Modèles Eloquent déjà en place

- [x] `Entreprise`
- [x] `Configuration`
- [x] `Role` (relation `belongsToMany` vers `Permission` via `role_permissions`)
- [x] `Permission`
- [x] `User` (avec `findForAuth()`, `hasPermission()`, relations `entreprise()` et `role()`)

À créer :
- [ ] `JournalActivite`

---

## 7. Décisions techniques

- Laravel Sanctum pour la gestion access token + refresh token
- Format exact de réponse API (wrapper standard type `{ data, message, errors }` ou brut) — à définir avant de généraliser les controllers
- Utilisation d'API Resources (`app/Http/Resources`) pour formatter les réponses `User`, `Role`, `Configuration` plutôt que de retourner les modèles bruts