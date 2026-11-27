<?php

namespace App\Http\Controllers\Api\Entreprise\Produit;

use App\Http\Controllers\Controller;
use App\Models\CategorieProduit;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CategorieProduitController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    /**
     * GET /entreprise/categories-produits
     */
    public function index(Request $request): JsonResponse
    {
        $query = CategorieProduit::where('entreprise_id', $request->user()->entreprise_id)
            ->orderBy('nom');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        return response()->json(['data' => $query->get()]);
    }

    /**
     * POST /entreprise/categories-produits
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_local'    => 'nullable|string|max:64',
            'nom'         => 'required|string|max:150',
            'description' => 'nullable|string',
            'actif'       => 'sometimes|boolean',
        ]);

        $validated['entreprise_id'] = $request->user()->entreprise_id;

        [$categorie, $rejeu] = $this->creerIdempotent(
            CategorieProduit::class,
            $validated['id_local'] ?? null,
            ['entreprise_id' => $validated['entreprise_id']],
            fn () => CategorieProduit::create($validated),
        );

        if ($rejeu) {
            return response()->json([
                'message'    => 'Catégorie déjà créée (rejeu de synchronisation).',
                'idempotent' => true,
                'data'       => $categorie,
            ]);
        }

        static::logSuccess('create', 'CategorieProduit', $categorie->id, null, $categorie->toArray());

        return response()->json([
            'message' => 'Catégorie créée.',
            'data'    => $categorie,
        ], 201);
    }

    /**
     * GET /entreprise/categories-produits/{id}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $categorie = CategorieProduit::where('entreprise_id', $request->user()->entreprise_id)
            ->withCount('produits')
            ->findOrFail($id);

        return response()->json(['data' => $categorie]);
    }

    /**
     * PUT /entreprise/categories-produits/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $categorie = CategorieProduit::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        $validated = $request->validate([
            'nom'         => 'sometimes|string|max:150',
            'description' => 'sometimes|nullable|string',
            'actif'       => 'sometimes|boolean',
        ]);

        $avant = $categorie->toArray();
        $categorie->update($validated);

        static::logSuccess('update', 'CategorieProduit', $categorie->id, $avant, $categorie->fresh()->toArray());

        return response()->json([
            'message' => 'Catégorie mise à jour.',
            'data'    => $categorie->fresh(),
        ]);
    }

    /**
     * DELETE /entreprise/categories-produits/{id}
     * Désactive la catégorie si aucun produit actif n'y est rattaché.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $categorie = CategorieProduit::where('entreprise_id', $request->user()->entreprise_id)
            ->withCount(['produits' => fn($q) => $q->where('actif', true)])
            ->findOrFail($id);

        if ($categorie->produits_count > 0) {
            return response()->json([
                'message' => 'Impossible de désactiver cette catégorie : elle contient encore des produits actifs.',
            ], 409);
        }

        $avant = $categorie->toArray();
        $categorie->update(['actif' => false]);

        static::logSuccess('delete', 'CategorieProduit', $categorie->id, $avant, $categorie->fresh()->toArray());

        return response()->json(['message' => 'Catégorie désactivée.']);
    }
}
