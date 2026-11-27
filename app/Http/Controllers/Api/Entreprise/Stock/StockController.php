<?php

namespace App\Http\Controllers\Api\Entreprise\Stock;

use App\Http\Controllers\Controller;
use App\Models\Stock;
use App\Models\StockLot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class StockController extends Controller
{
    /**
     * GET /entreprise/stocks
     *
     * Retourne tous les stocks de l'entreprise avec :
     *  - les relations produit, variante, entrepot
     *  - les lots actifs (quantite_restante > 0) pour FIFO/LIFO
     *  - la méthode de valorisation configurée
     *
     * Filtres optionnels :
     *  - entrepot_id  : filtrer par entrepôt
     *  - en_alerte    : ne retourner que les stocks sous le seuil d'alerte
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasPermission('stock.view')) {
            return response()->json(['message' => 'Action non autorisée.'], 403);
        }

        $query = Stock::with([
                'produit:id,nom,code_barre,a_variantes,seuil_alerte_stock,unite_mesure',
                'variante:id,nom,produit_id',
                'entrepot:id,nom',
            ])
            ->whereHas('entrepot', function ($q) use ($user) {
                $q->where('entreprise_id', $user->entreprise_id);
            });

        // Filtre par entrepôt
        if ($request->filled('entrepot_id')) {
            $query->where('entrepot_id', $request->integer('entrepot_id'));
        }
        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        $stocks = $query->orderBy('produit_id')->orderBy('entrepot_id')->get();

        // Filtre en_alerte (appliqué après chargement car la logique est dans le modèle)
        if ($request->boolean('en_alerte')) {
            $stocks = $stocks->filter(fn (Stock $s) => $s->estEnAlerte())->values();
        }

        // Charger les lots actifs pour chaque stock (FIFO/LIFO display)
        $stockIds = $stocks->pluck('id')->toArray();
        $lots = StockLot::whereIn('produit_id', $stocks->pluck('produit_id')->unique()->toArray())
            ->whereIn('entrepot_id', $stocks->pluck('entrepot_id')->unique()->toArray())
            ->where('quantite_restante', '>', 0)
            ->orderBy('created_at')
            ->get()
            ->groupBy(fn ($lot) => $lot->produit_id . '_' . ($lot->variante_id ?? 'null') . '_' . $lot->entrepot_id);

        // Méthode de valorisation de l'entreprise
        $methode = optional(
            \App\Models\Configuration::where('entreprise_id', $user->entreprise_id)->first()
        )->methode_valorisation_stock ?? 'CMP';

        $data = $stocks->map(function (Stock $stock) use ($lots) {
            $key = $stock->produit_id . '_' . ($stock->variante_id ?? 'null') . '_' . $stock->entrepot_id;
            $stockLots = $lots->get($key, collect());

            return [
                'id'                 => $stock->id,
                'produit_id'         => $stock->produit_id,
                'variante_id'        => $stock->variante_id,
                'entrepot_id'        => $stock->entrepot_id,
                'quantite'           => $stock->quantite,
                'seuil_alerte'       => $stock->seuil_alerte,
                'cout_moyen_pondere' => $stock->cout_moyen_pondere,
                'created_at'         => $stock->created_at?->toIso8601String(),
                'updated_at'         => $stock->updated_at?->toIso8601String(),
                'produit'            => $stock->produit,
                'variante'           => $stock->variante,
                'entrepot'           => $stock->entrepot,
                'lots'               => $stockLots->map(fn ($l) => [
                    'id'                  => $l->id,
                    'quantite_initiale'   => $l->quantite_initiale,
                    'quantite_restante'   => $l->quantite_restante,
                    'prix_achat_unitaire' => $l->prix_achat_unitaire,
                    'created_at'          => $l->created_at?->toIso8601String(),
                ])->values(),
            ];
        });

        return response()->json([
            'methode_valorisation' => $methode,
            'data'                 => $data,
        ]);
    }
}
