<?php

namespace App\Http\Controllers\Api\Entreprise\Finance;

use App\Http\Controllers\Controller;
use App\Models\CategorieDepense;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CategorieDepenseController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    /**
     * GET /entreprise/categories-depense
     */
    public function index(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;

        // S'assurer que l'entreprise dispose bien des catégories SYSCOHADA par défaut
        if (! CategorieDepense::where('entreprise_id', $entrepriseId)->exists()) {
            CategorieDepense::creerCategoriesParDefaut($entrepriseId);
        }

        $query = CategorieDepense::where('entreprise_id', $entrepriseId)
            ->orderBy('code_syscohada')
            ->orderBy('nom');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        return response()->json(['data' => $query->get()]);
    }

    /**
     * POST /entreprise/categories-depense
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_local'       => 'nullable|string|max:64',
            'nom'            => 'required|string|max:150',
            'code_syscohada' => 'nullable|string|max:20',
            'description'    => 'nullable|string',
            'actif'          => 'sometimes|boolean',
        ]);

        $validated['entreprise_id'] = $request->user()->entreprise_id;
        $validated['est_systeme']   = false;
        $validated['actif']         = $validated['actif'] ?? true;

        [$categorie, $rejeu] = $this->creerIdempotent(
            CategorieDepense::class,
            $validated['id_local'] ?? null,
            ['entreprise_id' => $validated['entreprise_id']],
            fn () => CategorieDepense::create($validated),
        );

        if ($rejeu) {
            return response()->json([
                'message'    => 'Catégorie de dépense déjà créée (rejeu de synchronisation).',
                'idempotent' => true,
                'data'       => $categorie,
            ]);
        }

        static::logSuccess('create', 'CategorieDepense', $categorie->id, null, $categorie->toArray());

        return response()->json([
            'message' => 'Catégorie de dépense créée.',
            'data'    => $categorie,
        ], 201);
    }

    /**
     * GET /entreprise/categories-depense/{id}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $categorie = CategorieDepense::where('entreprise_id', $request->user()->entreprise_id)
            ->withCount('depenses')
            ->findOrFail($id);

        return response()->json(['data' => $categorie]);
    }

    /**
     * PUT /entreprise/categories-depense/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $categorie = CategorieDepense::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        $validated = $request->validate([
            'nom'            => 'sometimes|string|max:150',
            'code_syscohada' => 'sometimes|nullable|string|max:20',
            'description'    => 'sometimes|nullable|string',
            'actif'          => 'sometimes|boolean',
        ]);

        $avant = $categorie->toArray();
        $categorie->update($validated);

        static::logSuccess('update', 'CategorieDepense', $categorie->id, $avant, $categorie->fresh()->toArray());

        return response()->json([
            'message' => 'Catégorie de dépense mise à jour.',
            'data'    => $categorie->fresh(),
        ]);
    }

    /**
     * DELETE /entreprise/categories-depense/{id}
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $categorie = CategorieDepense::where('entreprise_id', $request->user()->entreprise_id)
            ->withCount(['depenses' => fn ($q) => $q->where('statut', '!=', 'annulee')])
            ->findOrFail($id);

        if ($categorie->depenses_count > 0) {
            return response()->json([
                'message' => 'Impossible de désactiver cette catégorie : des dépenses actives y sont rattachées.',
            ], 409);
        }

        $avant = $categorie->toArray();
        $categorie->update(['actif' => false]);

        static::logSuccess('delete', 'CategorieDepense', $categorie->id, $avant, $categorie->fresh()->toArray());

        return response()->json(['message' => 'Catégorie de dépense désactivée.']);
    }
}
