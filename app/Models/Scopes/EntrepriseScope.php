<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Restreint toute requête Eloquent à l'entreprise de l'utilisateur connecté.
 *
 * Filet de sécurité (B6) : le cloisonnement reposait entièrement sur des
 * `where('entreprise_id', …)` écrits à la main dans chaque contrôleur. Un seul oubli
 * exposait les données d'une entreprise à une autre. Ce scope rend le cloisonnement
 * implicite ; les `where` manuels restent en place et deviennent redondants, ce qui
 * est voulu — on ne retire pas une ceinture parce qu'on ajoute des bretelles.
 *
 * Ce scope **ne remplace pas** la validation des références entrantes
 * (cf. `App\Rules\ExisteDansEntreprise`, B4) : la règle `exists:` de Laravel
 * interroge la table par le *query builder*, jamais par Eloquent, donc aucun global
 * scope ne s'y applique.
 *
 * Limites assumées, à connaître :
 * - Sans utilisateur résolu (console, seeder, job en file, route publique), le scope
 *   ne s'applique pas. C'est nécessaire — `AuthController::register` et les seeders
 *   écrivent avant qu'un utilisateur existe — et sans danger, ces contextes n'étant
 *   pas pilotés par une requête HTTP tierce.
 * - Les tables filles sans `entreprise_id` (`stocks`, `lignes_vente`, `lignes_facture`,
 *   `lignes_devis`, `lignes_inventaire`, `paiements_*`) ne peuvent pas être scopées
 *   ici : elles restent cloisonnées par leur parent.
 */
class EntrepriseScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        // `hasUser()` interroge le guard **déjà résolu** sans jamais déclencher de
        // résolution. C'est précisément ce qui rend ce scope applicable au modèle
        // `User` lui-même : lire `Auth::user()` ici provoquerait une récursion
        // infinie, Sanctum résolvant le `tokenable` de son token par une requête
        // Eloquent sur `users` — laquelle rappellerait ce scope, donc `Auth::user()`,
        // dont la mémoïsation n'est pas encore renseignée.
        if (! Auth::hasUser()) {
            return;
        }

        $entrepriseId = Auth::user()->entreprise_id;

        if ($entrepriseId === null) {
            return;
        }

        // Colonne qualifiée : sans le préfixe de table, la clause devient ambiguë
        // dès qu'une jointure amène une seconde colonne `entreprise_id`.
        $colonne = $model->getTable() . '.entreprise_id';

        if ($model->entrepriseNulleEstPartagee()) {
            $builder->where(function (Builder $requete) use ($colonne, $entrepriseId): void {
                $requete->where($colonne, $entrepriseId)->orWhereNull($colonne);
            });

            return;
        }

        $builder->where($colonne, $entrepriseId);
    }
}
