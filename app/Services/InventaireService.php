<?php

namespace App\Services;

use App\Models\Configuration;
use App\Models\Inventaire;
use App\Models\LigneInventaire;
use App\Models\Stock;
use Illuminate\Support\Facades\DB;

class InventaireService
{
    /**
     * Ouvre une session d'inventaire sur un entrepôt.
     *
     * - Bloque si un inventaire en_cours ou termine existe déjà sur cet entrepôt.
     * - Capture un snapshot des quantités théoriques actuelles par ligne de stock.
     * - Si un categorie_id est fourni, ne retient que les produits de cette catégorie.
     */
    public function ouvrir(int $entrepriseId, int $entrepotId, ?int $categorieId, int $userId, ?string $idLocal = null): Inventaire
    {
        return DB::transaction(function () use ($entrepriseId, $entrepotId, $categorieId, $userId, $idLocal) {

            // Vérifier qu'il n'y a pas déjà une session active sur cet entrepôt
            $actif = Inventaire::where('entrepot_id', $entrepotId)
                ->where('entreprise_id', $entrepriseId)
                ->whereIn('statut', ['en_cours', 'termine'])
                ->first();

            if ($actif) {
                throw new \App\Exceptions\InventaireDejaActifException($actif);
            }

            $inventaire = Inventaire::create([
                'entreprise_id'  => $entrepriseId,
                'id_local'       => $idLocal,
                'entrepot_id'    => $entrepotId,
                'categorie_id'   => $categorieId,
                'statut'         => 'en_cours',
                'user_id'        => $userId,
                'date_ouverture' => now(),
            ]);

            // Snapshot des stocks actifs de l'entrepôt
            $stocksQuery = Stock::where('entrepot_id', $entrepotId)
                ->whereHas('produit', function ($q) use ($entrepriseId, $categorieId) {
                    $q->where('entreprise_id', $entrepriseId)
                      ->where('actif', true);
                    if ($categorieId) {
                        $q->where('categorie_id', $categorieId);
                    }
                });

            foreach ($stocksQuery->get() as $stock) {
                LigneInventaire::create([
                    'inventaire_id'                 => $inventaire->id,
                    'produit_id'                    => $stock->produit_id,
                    'variante_id'                   => $stock->variante_id,
                    'quantite_theorique_ouverture'  => $stock->quantite,
                ]);
            }

            return $inventaire->fresh(['lignes.produit', 'lignes.variante', 'entrepot', 'categorie', 'user']);
        });
    }

    /**
     * Enregistre ou met à jour le comptage d'une ligne.
     *
     * @throws \InvalidArgumentException Si l'inventaire n'est plus modifiable.
     */
    public function saisirComptage(
        LigneInventaire $ligne,
        int $quantiteComptee,
        int $userId,
        bool $ecartConfirme = false
    ): LigneInventaire {
        $ligne->update([
            'quantite_comptee' => $quantiteComptee,
            'user_id'          => $userId,
            'compte_le'        => now(),
            'ecart_confirme'   => $ecartConfirme,
        ]);

        return $ligne->fresh(['produit', 'variante']);
    }

    /**
     * Passe le statut de l'inventaire à "termine".
     * Permet de signaler que le comptage est terminé, en attente de validation par un admin.
     */
    public function terminer(Inventaire $inventaire): Inventaire
    {
        if (! $inventaire->estModifiable()) {
            throw new \LogicException("Cet inventaire ne peut plus être terminé (statut : {$inventaire->statut}).");
        }

        $inventaire->update(['statut' => 'termine']);
        return $inventaire->fresh();
    }

    /**
     * Valide l'inventaire : recalcule les écarts avec la quantité fraîche,
     * génère les ajustements, puis clôture définitivement.
     *
     * IMPORTANT : l'écart est calculé sur la quantité ACTUELLE (pas le snapshot).
     */
    public function valider(Inventaire $inventaire, MouvementStockService $mouvementService): Inventaire
    {
        if ($inventaire->statut !== 'termine') {
            throw new \LogicException("L'inventaire doit être en statut 'termine' avant validation (statut actuel : {$inventaire->statut}).");
        }

        return DB::transaction(function () use ($inventaire, $mouvementService) {

            $inventaire->load('lignes');

            foreach ($inventaire->lignes as $ligne) {

                // Produit non compté → aucun ajustement (hypothèse #2 du spec)
                if (is_null($ligne->quantite_comptee)) {
                    continue;
                }

                // Quantité fraîche — source de vérité au moment de la validation
                $stockActuel = Stock::where('produit_id', $ligne->produit_id)
                    ->where('variante_id', $ligne->variante_id)
                    ->where('entrepot_id', $inventaire->entrepot_id)
                    ->lockForUpdate()
                    ->first();

                $quantiteTheoriqueActuelle = $stockActuel?->quantite ?? 0;
                $ecart = $ligne->quantite_comptee - $quantiteTheoriqueActuelle;

                if ($ecart === 0) {
                    continue; // Pas d'écart → rien à ajuster
                }

                $mouvementService->appliquer([
                    'entreprise_id' => $inventaire->entreprise_id,
                    'produit_id'    => $ligne->produit_id,
                    'variante_id'   => $ligne->variante_id,
                    'entrepot_id'   => $inventaire->entrepot_id,
                    'type'          => 'ajustement',
                    'quantite'      => abs($ecart),
                    'sens'          => $ecart > 0 ? 'positif' : 'negatif',
                    'motif'         => "Inventaire #{$inventaire->id} du " . $inventaire->date_ouverture->format('d/m/Y'),
                    'source_type'   => 'inventaire',
                    'source_id'     => $inventaire->id,
                    'user_id'       => $inventaire->user_id,
                ]);
            }

            $inventaire->update([
                'statut'       => 'valide',
                'date_cloture' => now(),
            ]);

            return $inventaire->fresh();
        });
    }

    /**
     * Annule la session — aucun ajustement généré.
     */
    public function annuler(Inventaire $inventaire): Inventaire
    {
        if (in_array($inventaire->statut, ['valide', 'annule'])) {
            throw new \LogicException("Impossible d'annuler un inventaire déjà {$inventaire->statut}.");
        }

        $inventaire->update([
            'statut'       => 'annule',
            'date_cloture' => now(),
        ]);

        return $inventaire->fresh();
    }

    /**
     * Retourne le seuil d'alerte d'écart configuré pour l'entreprise (défaut 20%).
     */
    public function getSeuilEcart(int $entrepriseId): int
    {
        $config = Configuration::where('entreprise_id', $entrepriseId)->first();
        return $config?->seuil_alerte_ecart_inventaire_pourcentage ?? 20;
    }
}
