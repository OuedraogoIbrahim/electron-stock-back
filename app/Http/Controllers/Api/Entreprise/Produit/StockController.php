<?php

namespace App\Http\Controllers\Api\Entreprise\Produit;

use App\Http\Controllers\Controller;
use App\Models\Configuration;
use App\Models\Stock;
use App\Models\StockLot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockController extends Controller
{
    /**
     * GET /entreprise/stocks
     *
     * Vue d'ensemble du stock avec filtres.
     * En mode FIFO ou LIFO, chaque ligne de stock inclut ses lots d'achat restants.
     */
    public function index(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;

        $methode = Configuration::where('entreprise_id', $entrepriseId)
            ->value('methode_valorisation_stock') ?? 'CMP';

        $query = Stock::whereHas('produit', function ($q) use ($entrepriseId) {
            $q->where('entreprise_id', $entrepriseId);
        })->with(['produit', 'variante', 'entrepot']);

        // Filtrer par entrepôt
        if ($request->filled('entrepot_id')) {
            $query->where('entrepot_id', $request->entrepot_id);
        }

        // Filtrer par produit
        if ($request->filled('produit_id')) {
            $query->where('produit_id', $request->produit_id);
        }

        // Filtrer par alerte de stock
        if ($request->boolean('en_alerte')) {
            $query->select('stocks.*')
                ->join('produits', 'stocks.produit_id', '=', 'produits.id')
                ->join('entreprises', 'produits.entreprise_id', '=', 'entreprises.id')
                ->join('configurations', 'entreprises.id', '=', 'configurations.entreprise_id')
                ->whereRaw('stocks.quantite <= COALESCE(stocks.seuil_alerte, produits.seuil_alerte_stock, configurations.seuil_alerte_stock_defaut)');
        }

        $stocks = $query->latest('stocks.updated_at')->paginate(20);

        // Ordre d'affichage des lots selon la méthode
        $ordreLots = ($methode === 'LIFO') ? 'desc' : 'asc';
        $avecLots  = in_array($methode, ['FIFO', 'LIFO']);

        $stocks->getCollection()->transform(function ($stock) use ($avecLots, $ordreLots, $entrepriseId) {
            $stock->est_en_alerte = $stock->estEnAlerte();

            if ($avecLots) {
                $stock->lots = StockLot::where('entreprise_id', $entrepriseId)
                    ->where('produit_id', $stock->produit_id)
                    ->where(function ($q) use ($stock) {
                        $stock->variante_id
                            ? $q->where('variante_id', $stock->variante_id)
                            : $q->whereNull('variante_id');
                    })
                    ->where('entrepot_id', $stock->entrepot_id)
                    ->where('quantite_restante', '>', 0)
                    ->orderBy('created_at', $ordreLots)
                    ->select([
                        'id',
                        'quantite_initiale',
                        'quantite_restante',
                        'prix_achat_unitaire',
                        'created_at',
                    ])
                    ->get();
            } else {
                $stock->lots = [];
            }

            return $stock;
        });

        return response()->json([
            ...$stocks->toArray(),
            'methode_valorisation' => $methode,
        ]);
    }
}
