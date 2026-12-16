<?php

namespace App\Http\Controllers\Api\Entreprise\Produit;

use App\Http\Controllers\Controller;
use App\Models\Entrepot;
use App\Models\Produit;
use App\Models\Stock;
use App\Models\VarianteProduit;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VarianteProduitController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    /**
     * GET /entreprise/produits/{produit_id}/variantes
     */
    public function index(Request $request, int $produitId): JsonResponse
    {
        $produit = Produit::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($produitId);

        $variantes = $produit->variantes()->orderBy('nom')->get();

        return response()->json(['data' => $variantes]);
    }

    /**
     * GET /entreprise/variantes-produits
     * Récupère TOUTES les variantes de produits de l'entreprise.
     */
    public function allVariantes(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;

        $query = VarianteProduit::whereHas('produit', function ($q) use ($entrepriseId) {
            $q->where('entreprise_id', $entrepriseId);
        })
        ->orderBy('nom');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        $variantes = $query->get();

        return response()->json(['data' => $variantes]);
    }

    /**
     * POST /entreprise/produits/{produit_id}/variantes
     */
    public function store(Request $request, int $produitId): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $produit = Produit::where('entreprise_id', $entrepriseId)->findOrFail($produitId);

        if (!$produit->a_variantes) {
            return response()->json([
                'message' => 'Ce produit n\'accepte pas les variantes. Modifiez l\'option a_variantes en premier lieu.',
            ], 422);
        }

        $validated = $request->validate([
            'id_local'   => 'nullable|string|max:64',
            'nom'        => 'required|string|max:150',
            'code_barre' => [
                'nullable',
                'string',
                'max:100',
                // Unique au sein des produits de l'entreprise
                Rule::unique('produits', 'code_barre')->where('entreprise_id', $entrepriseId),
                // Unique au sein des variantes de l'entreprise
                Rule::unique('variantes_produits', 'code_barre')->where(function ($query) use ($entrepriseId) {
                    $query->whereHas('produit', function ($q) use ($entrepriseId) {
                        $q->where('entreprise_id', $entrepriseId);
                    });
                })
            ],
            'attributs'  => 'nullable|array',
            'prix_achat' => 'nullable|numeric|min:0',
            'prix_vente' => 'nullable|numeric|min:0',
            'actif'      => 'sometimes|boolean',
        ]);

        $validated['nom'] = trim($validated['nom']);
        $idLocal = $validated['id_local'] ?? null;
        $rejeuIdempotent = $idLocal !== null && $produit->variantes()
            ->where('id_local', $idLocal)
            ->exists();

        if (! $rejeuIdempotent && $this->nomVarianteExiste($produit, $validated['nom'])) {
            throw ValidationException::withMessages([
                'nom' => 'Une variante portant ce nom existe déjà pour ce produit.',
            ]);
        }

        $validated['produit_id'] = $produit->id;

        [$variante, $rejeu] = $this->creerIdempotent(
            VarianteProduit::class,
            $validated['id_local'] ?? null,
            ['produit_id' => $produit->id],
            fn () => DB::transaction(function () use ($validated, $produit, $entrepriseId) {
                $variante = VarianteProduit::create($validated);

                // Récupérer tous les entrepôts actifs de l'entreprise pour initialiser le stock de la variante
                $entrepots = Entrepot::where('entreprise_id', $entrepriseId)->where('actif', true)->get();
                foreach ($entrepots as $entrepot) {
                    Stock::create([
                        'produit_id'  => $produit->id,
                        'variante_id' => $variante->id,
                        'entrepot_id' => $entrepot->id,
                        'quantite'    => 0,
                    ]);
                }

                return $variante;
            }),
        );

        if ($rejeu) {
            return response()->json([
                'message'    => 'Variante déjà créée (rejeu de synchronisation).',
                'idempotent' => true,
                'data'       => $variante,
            ]);
        }

        static::logSuccess('create', 'VarianteProduit', $variante->id, null, $variante->toArray());

        return response()->json([
            'message' => 'Variante créée.',
            'data'    => $variante,
        ], 201);
    }

    /**
     * PUT /entreprise/produits/{produit_id}/variantes/{id}
     */
    public function update(Request $request, int $produitId, int $id): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $produit = Produit::where('entreprise_id', $entrepriseId)->findOrFail($produitId);
        $variante = $produit->variantes()->findOrFail($id);

        $validated = $request->validate([
            'nom'        => 'sometimes|string|max:150',
            'code_barre' => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
                Rule::unique('produits', 'code_barre')->where('entreprise_id', $entrepriseId),
                Rule::unique('variantes_produits', 'code_barre')
                    ->ignore($variante->id)
                    ->where(function ($query) use ($entrepriseId) {
                        $query->whereHas('produit', function ($q) use ($entrepriseId) {
                            $q->where('entreprise_id', $entrepriseId);
                        });
                    })
            ],
            'attributs'  => 'sometimes|array',
            'prix_achat' => 'sometimes|nullable|numeric|min:0',
            'prix_vente' => 'sometimes|nullable|numeric|min:0',
            'actif'      => 'sometimes|boolean',
        ]);

        if (array_key_exists('nom', $validated)) {
            $validated['nom'] = trim($validated['nom']);
            if ($this->nomVarianteExiste($produit, $validated['nom'], $variante->id)) {
                throw ValidationException::withMessages([
                    'nom' => 'Une variante portant ce nom existe déjà pour ce produit.',
                ]);
            }
        }

        $avant = $variante->toArray();
        $variante->update($validated);

        static::logSuccess('update', 'VarianteProduit', $variante->id, $avant, $variante->fresh()->toArray());

        return response()->json([
            'message' => 'Variante mise à jour.',
            'data'    => $variante->fresh(),
        ]);
    }

    /**
     * DELETE /entreprise/produits/{produit_id}/variantes/{id}
     * Désactiver la variante (actif = false)
     */
    public function destroy(Request $request, int $produitId, int $id): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $produit = Produit::where('entreprise_id', $entrepriseId)->findOrFail($produitId);
        $variante = $produit->variantes()->findOrFail($id);

        $avant = $variante->toArray();
        $variante->update(['actif' => false]);

        static::logSuccess('delete', 'VarianteProduit', $variante->id, $avant, $variante->fresh()->toArray());

        return response()->json(['message' => 'Variante désactivée.']);
    }

    private function nomVarianteExiste(
        Produit $produit,
        string $nom,
        ?int $ignorerId = null,
    ): bool {
        $nomNormalise = mb_strtolower(trim($nom));

        return $produit->variantes()
            ->when($ignorerId !== null, fn ($query) => $query->where('id', '!=', $ignorerId))
            ->get(['id', 'nom'])
            ->contains(
                fn (VarianteProduit $variante) => mb_strtolower(trim((string) $variante->nom)) === $nomNormalise,
            );
    }
}
