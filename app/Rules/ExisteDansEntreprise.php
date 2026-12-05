<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Remplace `exists:<table>,id` en restreignant la vérification à l'entreprise
 * de l'utilisateur connecté (B4).
 *
 * Pourquoi une règle dédiée plutôt que le global scope de B6 : la règle `exists:`
 * de Laravel est résolue par `DatabasePresenceVerifier`, qui interroge la table
 * par le *query builder*. Elle ne passe donc jamais par Eloquent et **aucun global
 * scope ne s'y applique**. Sans cette règle, un token de l'entreprise A pouvait
 * référencer un produit, un entrepôt ou un lot de l'entreprise B et le faire
 * accepter par la validation.
 *
 * Le message renvoyé reste « … n'existe pas. » : il ne distingue pas une ligne
 * absente d'une ligne appartenant à une autre entreprise, pour ne pas confirmer à
 * un appelant qu'un identifiant existe ailleurs. La tentative est en revanche
 * journalisée en `warning`, donc détectable côté exploitation.
 *
 * Comportement volontairement conservé de `exists:` : les lignes supprimées en
 * douceur (`deleted_at`) restent acceptées. Les filtrer serait un changement de
 * comportement distinct, hors du périmètre du cloisonnement.
 */
class ExisteDansEntreprise implements ValidationRule
{
    /** La table porte elle-même `entreprise_id`. */
    private const DIRECTE = 'directe';

    /** Idem, mais `entreprise_id NULL` désigne une ligne partagée entre entreprises. */
    private const DIRECTE_OU_NUL = 'directe_ou_nul';

    /**
     * Comment chaque table se rattache à une entreprise.
     *
     * Cette carte est le seul endroit du code où cette connaissance est écrite :
     * c'est précisément ce qui manquait, chaque `exists:` la présupposant sans
     * jamais l'exprimer. Un tableau `[table, colonne]` signifie que la table ne
     * porte pas `entreprise_id` et qu'il faut remonter au parent indiqué.
     *
     * @var array<string, string|array{0: string, 1: string}>
     */
    private const RATTACHEMENT = [
        'categories_produits'    => self::DIRECTE,
        'produits'               => self::DIRECTE,
        'entrepots'              => self::DIRECTE,
        'clients'                => self::DIRECTE,
        'fournisseurs'           => self::DIRECTE,
        'sessions_caisse'        => self::DIRECTE,
        'ventes'                 => self::DIRECTE,
        'factures'               => self::DIRECTE,
        'devis'                  => self::DIRECTE,
        'inventaires'            => self::DIRECTE,
        'receptions_fournisseur' => self::DIRECTE,
        'stock_lots'             => self::DIRECTE,
        'mouvements_stock'       => self::DIRECTE,
        'users'                  => self::DIRECTE,
        'categories_depense'     => self::DIRECTE,
        'depenses'               => self::DIRECTE,
        'comptes_tresorerie'     => self::DIRECTE,
        'mouvements_tresorerie'  => self::DIRECTE,
        'declarations_tva'       => self::DIRECTE,

        // Un rôle système est commun à toutes les entreprises (`entreprise_id NULL`) :
        // sans ce cas, aucun utilisateur ne pourrait plus se voir attribuer
        // « Administrateur », « Vendeur », « Magasinier » ni « Comptable ».
        'roles'                  => self::DIRECTE_OU_NUL,

        // `variantes_produits` ne porte pas `entreprise_id` : elle se rattache
        // par son produit.
        'variantes_produits'     => ['produits', 'produit_id'],
    ];

    /**
     * Libellé par défaut, choisi pour reproduire mot pour mot les messages que
     * les `messages()` des requêtes rendaient jusqu'ici.
     *
     * @var array<string, string>
     */
    private const LIBELLE = [
        'categories_produits'    => 'La catégorie sélectionnée',
        'produits'               => 'Ce produit',
        'entrepots'              => 'Cet entrepôt',
        'clients'                => 'Ce client',
        'fournisseurs'           => 'Ce fournisseur',
        'sessions_caisse'        => 'Cette session de caisse',
        'ventes'                 => 'Cette vente',
        'factures'               => 'Cette facture',
        'devis'                  => 'Ce devis',
        'inventaires'            => 'Cet inventaire',
        'receptions_fournisseur' => 'Cette réception',
        'stock_lots'             => 'Le lot sélectionné',
        'mouvements_stock'       => 'Ce mouvement de stock',
        'users'                  => 'Cet utilisateur',
        'roles'                  => 'Ce rôle',
        'variantes_produits'     => 'Cette variante',
        'categories_depense'     => 'La catégorie de dépense sélectionnée',
        'depenses'               => 'Cette dépense',
        'comptes_tresorerie'     => 'Ce compte de trésorerie',
        'mouvements_tresorerie'  => 'Ce mouvement de trésorerie',
        'declarations_tva'       => 'Cette déclaration de TVA',
    ];

    /**
     * @param  string       $table    Table à interroger, présente dans self::RATTACHEMENT.
     * @param  string|null  $message  Message d'erreur, si le libellé par défaut ne convient pas.
     * @param  string       $colonne  Colonne à comparer (par défaut la clé primaire).
     */
    public function __construct(
        private readonly string $table,
        private readonly ?string $message = null,
        private readonly string $colonne = 'id',
    ) {
        if (! array_key_exists($this->table, self::RATTACHEMENT)) {
            throw new InvalidArgumentException(
                "ExisteDansEntreprise : rattachement inconnu pour la table « {$this->table} ». "
                . 'Déclarez-la dans self::RATTACHEMENT en précisant comment elle se rattache '
                . 'à une entreprise, plutôt que de revenir à un `exists:` non cloisonné.'
            );
        }
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // L'absence de valeur relève de `required` / `nullable`, pas de cette règle.
        if ($value === null || $value === '') {
            return;
        }

        $entrepriseId = Auth::user()?->entreprise_id;

        // Aucune entreprise dans le contexte : on refuse. Ces règles ne sont posées
        // que sur des routes authentifiées ; y arriver sans entreprise signifie que
        // le cloisonnement ne *peut pas* être vérifié — donc qu'il ne l'est pas.
        if ($entrepriseId === null) {
            $fail($this->messageDefaut());

            return;
        }

        $requete = DB::table($this->table)->where($this->colonne, $value);

        if ($this->cloisonner(clone $requete, $entrepriseId)->exists()) {
            return;
        }

        // La ligne existe, mais relève d'une autre entreprise : c'est une tentative
        // de franchissement du cloisonnement, et non un identifiant obsolète.
        // Journalisée pour être détectable, sans que la réponse la confirme.
        if ($requete->exists()) {
            Log::warning('Référence inter-entreprises refusée à la validation.', [
                'table'         => $this->table,
                'attribut'      => $attribute,
                'valeur'        => $value,
                'entreprise_id' => $entrepriseId,
                'user_id'       => Auth::id(),
            ]);
        }

        $fail($this->messageDefaut());
    }

    /**
     * Applique à la requête la restriction correspondant au rattachement de la table.
     */
    private function cloisonner(Builder $requete, int $entrepriseId): Builder
    {
        $rattachement = self::RATTACHEMENT[$this->table];

        if (is_array($rattachement)) {
            [$tableParente, $colonneParente] = $rattachement;

            return $requete->whereIn(
                $colonneParente,
                fn (Builder $sous) => $sous->select('id')
                    ->from($tableParente)
                    ->where('entreprise_id', $entrepriseId)
            );
        }

        if ($rattachement === self::DIRECTE_OU_NUL) {
            return $requete->where(
                fn (Builder $sous) => $sous->where('entreprise_id', $entrepriseId)
                    ->orWhereNull('entreprise_id')
            );
        }

        return $requete->where('entreprise_id', $entrepriseId);
    }

    private function messageDefaut(): string
    {
        return $this->message
            ?? (self::LIBELLE[$this->table] ?? 'Cette référence') . " n'existe pas.";
    }
}
