<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Idempotence des écritures poussées par la synchronisation offline.
 *
 * Le client génère un `id_local` avant d'enregistrer l'opération hors ligne et
 * le renvoie à chaque tentative. Si la réponse HTTP de la première tentative
 * est perdue (coupure réseau après le commit), l'item reste « en attente »
 * côté client et sera rejoué : sans cette garde, le rejeu créerait une seconde
 * vente, un second mouvement de stock, un second paiement.
 *
 * Contrat de réponse côté contrôleur : même corps que la création, mais en
 * `200` avec `idempotent: true`, pour que le client traite les deux cas
 * indifféremment tout en gardant la trace du rejeu.
 */
trait HandlesIdempotency
{
    /**
     * Crée l'enregistrement, ou retourne celui déjà créé par une tentative
     * précédente du même item de synchronisation.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $scope  cloisonnement de l'index unique
     *                                       (ex. ['entreprise_id' => 1])
     * @param  callable(): Model  $creer
     * @return array{0: Model, 1: bool}  [enregistrement, s'agit-il d'un rejeu]
     */
    protected function creerIdempotent(string $modelClass, ?string $idLocal, array $scope, callable $creer): array
    {
        if ($existant = $this->trouverParIdLocal($modelClass, $idLocal, $scope)) {
            return [$existant, true];
        }

        try {
            return [$creer(), false];
        } catch (UniqueConstraintViolationException $e) {
            // Course entre deux rejeux simultanés du même item : l'autre requête
            // a déjà commité. Toute autre violation d'unicité est propagée.
            $existant = $this->trouverParIdLocal($modelClass, $idLocal, $scope);

            if (! $existant) {
                throw $e;
            }

            return [$existant, true];
        }
    }

    /**
     * Retourne l'enregistrement déjà créé par une tentative précédente, ou null.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $scope
     */
    protected function trouverParIdLocal(string $modelClass, ?string $idLocal, array $scope): ?Model
    {
        if (blank($idLocal)) {
            return null;
        }

        return $modelClass::where($scope)->where('id_local', $idLocal)->first();
    }
}
