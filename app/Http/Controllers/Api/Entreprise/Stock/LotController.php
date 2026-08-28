<?php

namespace App\Http\Controllers\Api\Entreprise\Stock;

use App\Http\Controllers\Controller;
use App\Models\StockLot;
use App\Rules\ExisteDansEntreprise;
use App\Traits\Auditable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Gestion des opérations avancées sur les lots de stock.
 * Actuellement : fusion de lots de même prix.
 */
class LotController extends Controller
{
    use Auditable;

    /**
     * POST /entreprise/stock-lots/fusionner
     *
     * Fusionne plusieurs lots en un seul lot consolidé.
     *
     * Contraintes :
     *  - Minimum 2 lots
     *  - Même entreprise, même produit, même variante, même entrepôt
     *  - Même prix_achat_unitaire (à 0.01 XOF près)
     *  - quantite_restante > 0 sur chacun
     *
     * Le lot résultant a :
     *  - quantite_restante = somme des restantes
     *  - quantite_initiale = idem (nouveau lot consolidé)
     *  - prix_achat_unitaire = prix commun
     *  - created_at = maintenant
     *  - mouvement_id = null (fusion manuelle)
     */
    public function fusionner(Request $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        // ── Vérification de la permission ────────────────────────────────────
        if (! $user->hasPermission('stock.lot.merge')) {
            return response()->json([
                'message' => 'Accès refusé — seuls les administrateurs peuvent fusionner des lots.',
            ], 403);
        }

        // ── Validation de la requête ──────────────────────────────────────────
        $validated = $request->validate([
            'lot_ids'   => ['required', 'array', 'min:2'],
            'lot_ids.*' => ['required', 'integer', new ExisteDansEntreprise('stock_lots', 'Un ou plusieurs lots sélectionnés n\'existent pas.')],
        ], [
            'lot_ids.required'   => 'Sélectionnez au moins 2 lots à fusionner.',
            'lot_ids.min'        => 'Il faut au minimum 2 lots pour effectuer une fusion.',
        ]);

        $lotIds = $validated['lot_ids'];

        return DB::transaction(function () use ($lotIds, $user) {

            // ── Charger les lots avec verrouillage pessimiste ─────────────────
            $lots = StockLot::whereIn('id', $lotIds)
                ->lockForUpdate()
                ->get();

            if ($lots->count() !== count($lotIds)) {
                return response()->json([
                    'message' => 'Un ou plusieurs lots sont introuvables.',
                ], 422);
            }

            // ── Vérifier : même entreprise ────────────────────────────────────
            $entrepriseIds = $lots->pluck('entreprise_id')->unique();
            if ($entrepriseIds->count() > 1 || $entrepriseIds->first() !== $user->entreprise_id) {
                return response()->json([
                    'message' => 'Tous les lots doivent appartenir à votre entreprise.',
                ], 422);
            }

            // ── Vérifier : même produit + variante + entrepôt ─────────────────
            $produitIds   = $lots->pluck('produit_id')->unique();
            $varianteIds  = $lots->pluck('variante_id')->unique();
            $entrepotIds  = $lots->pluck('entrepot_id')->unique();

            if ($produitIds->count() > 1) {
                return response()->json([
                    'message' => 'Tous les lots doivent concerner le même produit.',
                ], 422);
            }
            if ($varianteIds->count() > 1) {
                return response()->json([
                    'message' => 'Tous les lots doivent concerner la même variante.',
                ], 422);
            }
            if ($entrepotIds->count() > 1) {
                return response()->json([
                    'message' => 'Tous les lots doivent être dans le même entrepôt.',
                ], 422);
            }

            // ── Vérifier : même prix unitaire (tolérance 0.01) ───────────────
            $prix        = (float) $lots->first()->prix_achat_unitaire;
            $prixUniques = $lots->filter(fn ($l) => abs((float) $l->prix_achat_unitaire - $prix) > 0.01);
            if ($prixUniques->isNotEmpty()) {
                return response()->json([
                    'message' => 'Tous les lots sélectionnés doivent avoir le même prix d\'achat unitaire.',
                ], 422);
            }

            // ── Vérifier : quantité restante > 0 sur chacun ──────────────────
            $lotsVides = $lots->filter(fn ($l) => $l->quantite_restante <= 0);
            if ($lotsVides->isNotEmpty()) {
                return response()->json([
                    'message' => 'Certains lots sélectionnés ont une quantité restante de 0 et ne peuvent pas être fusionnés.',
                ], 422);
            }

            // ── Snapshot avant fusion (pour le journal d'activité) ────────────
            $avant = $lots->map(fn ($l) => [
                'id'                  => $l->id,
                'quantite_restante'   => $l->quantite_restante,
                'prix_achat_unitaire' => $l->prix_achat_unitaire,
            ])->values()->toArray();

            // ── Calcul du lot résultant ───────────────────────────────────────
            $totalRestante = $lots->sum('quantite_restante');
            $premier       = $lots->first();

            // ── Supprimer les anciens lots ────────────────────────────────────
            StockLot::whereIn('id', $lotIds)->delete();

            // ── Créer le lot fusionné ─────────────────────────────────────────
            $lotFusionne = StockLot::create([
                'entreprise_id'       => $user->entreprise_id,
                'mouvement_id'        => null,        // fusion manuelle, pas de mouvement source
                'produit_id'          => $premier->produit_id,
                'variante_id'         => $premier->variante_id,
                'entrepot_id'         => $premier->entrepot_id,
                'quantite_initiale'   => $totalRestante,
                'quantite_restante'   => $totalRestante,
                'prix_achat_unitaire' => $prix,
            ]);

            // ── Journal d'activité ────────────────────────────────────────────
            self::logSuccess(
                action:     'lot_merge',
                entiteType: 'StockLot',
                entiteId:   $lotFusionne->id,
                avant:      ['lots_fusionnes' => $avant],
                apres:      [
                    'id'                  => $lotFusionne->id,
                    'quantite_restante'   => $lotFusionne->quantite_restante,
                    'prix_achat_unitaire' => $lotFusionne->prix_achat_unitaire,
                ],
            );

            return response()->json([
                'message'      => "Fusion réussie — {$lots->count()} lots fusionnés en un seul lot de {$totalRestante} unité(s).",
                'lot_fusionne' => [
                    'id'                  => $lotFusionne->id,
                    'quantite_restante'   => $lotFusionne->quantite_restante,
                    'quantite_initiale'   => $lotFusionne->quantite_initiale,
                    'prix_achat_unitaire' => (float) $lotFusionne->prix_achat_unitaire,
                    'created_at'          => $lotFusionne->created_at?->toIso8601String(),
                ],
                'lots_supprimes' => $lotIds,
            ], 200);
        });
    }
}
