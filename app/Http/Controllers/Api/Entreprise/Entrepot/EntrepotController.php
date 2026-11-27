<?php

namespace App\Http\Controllers\Api\Entreprise\Entrepot;

use App\Http\Controllers\Controller;
use App\Models\Entrepot;
use App\Models\Produit;
use App\Models\Stock;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EntrepotController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    /**
     * GET /entreprise/entrepots
     */
    public function index(Request $request): JsonResponse
    {
        $query = Entrepot::where('entreprise_id', $request->user()->entreprise_id)
            ->orderBy('est_principal', 'desc')
            ->orderBy('nom');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        return response()->json(['data' => $query->get()]);
    }

    /**
     * POST /entreprise/entrepots
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_local' => 'nullable|string|max:64',
            'nom'     => 'required|string|max:150',
            'adresse' => 'nullable|string|max:255',
            'actif'   => 'sometimes|boolean',
        ]);

        $entrepriseId = $request->user()->entreprise_id;
        $validated['entreprise_id'] = $entrepriseId;
        $validated['est_principal'] = false; // le principal est créé à l'inscription uniquement

        [$entrepot, $rejeu] = $this->creerIdempotent(
            Entrepot::class,
            $validated['id_local'] ?? null,
            ['entreprise_id' => $entrepriseId],
            fn () => DB::transaction(function () use ($validated, $entrepriseId) {
                $entrepot = Entrepot::create($validated);

                // Récupérer tous les produits de l'entreprise pour initialiser le stock pour ce nouvel entrepôt
                $produits = Produit::where('entreprise_id', $entrepriseId)->with('variantes')->get();

                foreach ($produits as $produit) {
                    if ($produit->a_variantes) {
                        // Si le produit a des variantes, créer une ligne de stock pour chaque variante
                        foreach ($produit->variantes as $variante) {
                            Stock::create([
                                'produit_id'  => $produit->id,
                                'variante_id' => $variante->id,
                                'entrepot_id' => $entrepot->id,
                                'quantite'    => 0,
                            ]);
                        }
                    } else {
                        // Sinon, créer une ligne de stock pour le produit simple
                        Stock::create([
                            'produit_id'  => $produit->id,
                            'variante_id' => null,
                            'entrepot_id' => $entrepot->id,
                            'quantite'    => 0,
                        ]);
                    }
                }

                return $entrepot;
            }),
        );

        if ($rejeu) {
            return response()->json([
                'message'    => 'Entrepôt déjà créé (rejeu de synchronisation).',
                'idempotent' => true,
                'data'       => $entrepot,
            ]);
        }

        static::logSuccess('create', 'Entrepot', $entrepot->id, null, $entrepot->toArray());

        return response()->json([
            'message' => 'Entrepôt créé.',
            'data'    => $entrepot,
        ], 201);
    }

    /**
     * GET /entreprise/entrepots/{id}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $entrepot = Entrepot::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        return response()->json(['data' => $entrepot]);
    }

    /**
     * PUT /entreprise/entrepots/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $entrepot = Entrepot::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        $validated = $request->validate([
            'nom'     => 'sometimes|string|max:150',
            'adresse' => 'sometimes|nullable|string|max:255',
            'actif'   => 'sometimes|boolean',
        ]);

        $avant = $entrepot->toArray();
        $entrepot->update($validated);

        static::logSuccess('update', 'Entrepot', $entrepot->id, $avant, $entrepot->fresh()->toArray());

        return response()->json([
            'message' => 'Entrepôt mis à jour.',
            'data'    => $entrepot->fresh(),
        ]);
    }

    /**
     * DELETE /entreprise/entrepots/{id}
     * Désactive un entrepôt (actif = false).
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $entrepot = Entrepot::where('entreprise_id', $request->user()->entreprise_id)
            ->withSum('stocks', 'quantite')
            ->findOrFail($id);

        // Ne pas désactiver le seul entrepôt principal actif
        if ($entrepot->est_principal) {
            $nbActifs = Entrepot::where('entreprise_id', $request->user()->entreprise_id)
                ->where('actif', true)
                ->count();

            if ($nbActifs <= 1) {
                return response()->json([
                    'message' => 'Impossible de désactiver le seul entrepôt principal actif.',
                ], 403);
            }
        }

        // Ne pas désactiver si du stock y est encore présent
        if ($entrepot->stocks_sum_quantite > 0) {
            return response()->json([
                'message' => 'Cet entrepôt contient encore du stock. Transférez ou ajustez le stock avant de le désactiver.',
            ], 409);
        }

        $avant = $entrepot->toArray();
        $entrepot->update(['actif' => false]);

        static::logSuccess('delete', 'Entrepot', $entrepot->id, $avant, $entrepot->fresh()->toArray());

        return response()->json(['message' => 'Entrepôt désactivé.']);
    }
}
