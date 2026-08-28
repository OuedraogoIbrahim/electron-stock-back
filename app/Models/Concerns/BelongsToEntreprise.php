<?php

namespace App\Models\Concerns;

use App\Models\Scopes\EntrepriseScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * À placer sur tout modèle dont la table porte `entreprise_id` (B6).
 *
 * Apporte deux garanties :
 * 1. **En lecture** — toute requête est restreinte à l'entreprise connectée
 *    (cf. `EntrepriseScope` pour le détail et les limites).
 * 2. **En écriture** — `entreprise_id` est renseigné automatiquement à la création
 *    quand l'appelant l'a omis, au lieu de laisser passer un `NULL` silencieux
 *    ou de dépendre d'un `$validated['entreprise_id'] = …` que l'on peut oublier.
 *    Une valeur déjà posée n'est jamais écrasée : les contrôleurs qui la
 *    renseignent explicitement gardent la main.
 */
trait BelongsToEntreprise
{
    public static function bootBelongsToEntreprise(): void
    {
        static::addGlobalScope(new EntrepriseScope());

        static::creating(function (Model $modele): void {
            if ($modele->getAttribute('entreprise_id') !== null) {
                return;
            }

            // Même précaution que dans le scope : ne rien déduire hors requête
            // authentifiée (seeders, console, inscription d'une entreprise).
            if (! Auth::hasUser()) {
                return;
            }

            $modele->setAttribute('entreprise_id', Auth::user()->entreprise_id);
        });
    }

    /**
     * Une ligne à `entreprise_id NULL` est-elle partagée par toutes les entreprises ?
     *
     * Faux par défaut : `NULL` est alors une anomalie, et la ligne reste invisible.
     * Seul `Role` répond vrai — un rôle système (`entreprise_id NULL`, `est_systeme`)
     * est délibérément commun à toutes les entreprises, comme le documente la
     * migration `0001_00_20_225313_create_roles_table`.
     */
    public function entrepriseNulleEstPartagee(): bool
    {
        return false;
    }
}
