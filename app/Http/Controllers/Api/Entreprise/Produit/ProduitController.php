<?php

namespace App\Http\Controllers\Api\Entreprise\Produit;

use App\Http\Controllers\Controller;
use App\Models\CategorieProduit;
use App\Models\Entrepot;
use App\Models\Produit;
use App\Models\Stock;
use App\Models\VarianteProduit;
use App\Rules\ExisteDansEntreprise;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ProduitController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    /**
     * GET /entreprise/produits
     * Liste paginée avec filtres (catégorie, actif, recherche par nom/code-barres).
     */
    public function index(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;

        $query = Produit::where('entreprise_id', $entrepriseId)
            ->with(['categorie:id,nom']);

        // Filtre par catégorie
        if ($request->filled('categorie_id')) {
            $query->where('categorie_id', $request->categorie_id);
        }

        // Filtre par statut actif
        if ($request->has('actif')) {
            $query->where('actif', $request->boolean('actif'));
        }

        // Filtre de synchronisation incrémentale (B11)
        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        // Recherche par nom ou code-barres
        if ($request->filled('recherche')) {
            $search = $request->recherche;
            $query->where(function ($q) use ($search) {
                $q->where('nom', 'like', "%{$search}%")
                  ->orWhere('code_barre', 'like', "%{$search}%")
                  ->orWhereHas('variantes', function ($qv) use ($search) {
                      $qv->where('nom', 'like', "%{$search}%")
                        ->orWhere('code_barre', 'like', "%{$search}%");
                  });
            });
        }

        $produits = $query->latest()->paginate(15);

        // Ajouter quantite_totale sur chaque produit
        $produits->getCollection()->transform(function ($produit) {
            $produit->quantite_totale = $produit->quantiteTotale();
            return $produit;
        });

        Log::info($produits);
        return response()->json($produits);
    }

    /**
     * GET /entreprise/produits/sync
     * Endpoint pour la synchronisation complète (sans pagination)
     */
    public function sync(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;

        $query = Produit::where('entreprise_id', $entrepriseId)
            ->with(['categorie', 'variantes'])
            ->latest();

        // Filtre de synchronisation incrémentale (B11)
        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        $produits = $query->get(); // get() au lieu de paginate() pour récupérer toutes les données

        // Ajouter quantite_totale sur chaque produit
        $produits->transform(function ($produit) {
            $produit->quantite_totale = $produit->quantiteTotale();
            return $produit;
        });

        return response()->json(['data' => $produits]);
    }

    /**
     * POST /entreprise/produits
     * Création d'un produit (et ses variantes si applicable).
     */
    public function store(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;

        $validated = $request->validate([
            'id_local'           => 'nullable|string|max:64',
            'categorie_id'       => ['required', new ExisteDansEntreprise('categories_produits')],
            'nom'                => 'required|string|max:150',
            'description'        => 'nullable|string',
            'code_barre'         => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('produits', 'code_barre')->where('entreprise_id', $entrepriseId)
            ],
            'unite_mesure'       => 'sometimes|string|max:50',
            'prix_achat'         => 'required|numeric|min:0',
            'prix_vente'         => 'required|numeric|min:0',
            'taux_tva'           => 'nullable|numeric|min:0|max:100',
            'a_variantes'        => 'required|boolean',
            'seuil_alerte_stock' => 'nullable|integer|min:0',

            // Si variantes = true
            'variantes'          => 'required_if:a_variantes,true|array',
            'variantes.*.nom'    => 'required_with:variantes|string|max:150',
            'variantes.*.code_barre' => 'nullable|string|max:100',
            'variantes.*.attributs'  => 'nullable|array',
            'variantes.*.prix_achat' => 'nullable|numeric|min:0',
            'variantes.*.prix_vente' => 'nullable|numeric|min:0',
        ]);

        // Validation logique : vérifier que si a_variantes est true, le tableau n'est pas vide
        if ($validated['a_variantes'] && empty($request->variantes)) {
            return response()->json([
                'message' => 'Au moins une variante est requise lorsque le produit gère des variantes.',
                'errors' => ['variantes' => ['Le tableau des variantes ne peut pas être vide.']]
            ], 422);
        }

        // Vérifier les codes-barres uniques des variantes au niveau de l'entreprise
        if (!empty($request->variantes)) {
            foreach ($request->variantes as $idx => $v) {
                if (!empty($v['code_barre'])) {
                    // Unique dans produits
                    $existsInProduits = Produit::where('entreprise_id', $entrepriseId)
                        ->where('code_barre', $v['code_barre'])
                        ->exists();
                    // Unique dans variantes
                    $existsInVariantes = VarianteProduit::whereHas('produit', function ($qp) use ($entrepriseId) {
                        $qp->where('entreprise_id', $entrepriseId);
                    })->where('code_barre', $v['code_barre'])->exists();

                    if ($existsInProduits || $existsInVariantes) {
                        return response()->json([
                            'message' => "Le code-barre '{$v['code_barre']}' est déjà attribué.",
                            'errors' => ["variantes.{$idx}.code_barre" => ["Ce code-barre est déjà pris."]]
                        ], 422);
                    }
                }
            }
        }

        $validated['entreprise_id'] = $entrepriseId;

        [$result, $rejeu] = $this->creerIdempotent(
            Produit::class,
            $validated['id_local'] ?? null,
            ['entreprise_id' => $entrepriseId],
            fn () => $this->creerProduitAvecStocks($validated, $request, $entrepriseId),
        );

        if ($rejeu) {
            return response()->json([
                'message'    => 'Produit déjà créé (rejeu de synchronisation).',
                'idempotent' => true,
                'data'       => $result->load(['categorie', 'variantes']),
            ]);
        }

        static::logSuccess('create', 'Produit', $result->id, null, $result->load('variantes')->toArray());

        return response()->json([
            'message' => 'Produit créé avec succès.',
            'data'    => $result->load(['categorie', 'variantes']),
        ], 201);
    }

    /**
     * Crée le produit, ses variantes et initialise le stock à 0 dans chaque
     * entrepôt actif de l'entreprise.
     */
    private function creerProduitAvecStocks(array $validated, Request $request, int $entrepriseId): Produit
    {
        return DB::transaction(function () use ($validated, $request, $entrepriseId) {
            $produit = Produit::create($validated);

            // Récupérer tous les entrepôts actifs de l'entreprise pour initialiser le stock
            $entrepots = Entrepot::where('entreprise_id', $entrepriseId)->where('actif', true)->get();

            if ($validated['a_variantes']) {
                foreach ($request->variantes as $v) {
                    $variante = VarianteProduit::create([
                        'produit_id' => $produit->id,
                        'nom'        => $v['nom'],
                        'code_barre' => $v['code_barre'] ?? null,
                        'attributs'  => $v['attributs'] ?? null,
                        'prix_achat' => $v['prix_achat'] ?? null,
                        'prix_vente' => $v['prix_vente'] ?? null,
                        'actif'      => true,
                    ]);

                    // Initialiser le stock pour cette variante dans chaque entrepôt
                    foreach ($entrepots as $entrepot) {
                        Stock::create([
                            'produit_id'  => $produit->id,
                            'variante_id' => $variante->id,
                            'entrepot_id' => $entrepot->id,
                            'quantite'    => 0,
                        ]);
                    }
                }
            } else {
                // Initialiser le stock pour le produit simple dans chaque entrepôt
                foreach ($entrepots as $entrepot) {
                    Stock::create([
                        'produit_id'  => $produit->id,
                        'variante_id' => null,
                        'entrepot_id' => $entrepot->id,
                        'quantite'    => 0,
                    ]);
                }
            }

            return $produit;
        });
    }

    /**
     * GET /entreprise/produits/{id}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $produit = Produit::where('entreprise_id', $request->user()->entreprise_id)
            ->with(['categorie', 'variantes', 'stocks.entrepot'])
            ->findOrFail($id);

        $produit->quantite_totale = $produit->quantiteTotale();

        return response()->json(['data' => $produit]);
    }

    /**
     * PUT /entreprise/produits/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $produit = Produit::where('entreprise_id', $entrepriseId)->findOrFail($id);

        $validated = $request->validate([
            'categorie_id'       => ['sometimes', new ExisteDansEntreprise('categories_produits')],
            'nom'                => 'sometimes|string|max:150',
            'description'        => 'sometimes|nullable|string',
            'code_barre'         => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
                Rule::unique('produits', 'code_barre')->ignore($produit->id)->where('entreprise_id', $entrepriseId)
            ],
            'unite_mesure'       => 'sometimes|string|max:50',
            'prix_achat'         => 'sometimes|numeric|min:0',
            'prix_vente'         => 'sometimes|numeric|min:0',
            'taux_tva'           => 'sometimes|nullable|numeric|min:0|max:100',
            'seuil_alerte_stock' => 'sometimes|nullable|integer|min:0',
            'actif'              => 'sometimes|boolean',
        ]);

        $avant = $produit->toArray();
        $produit->update($validated);

        static::logSuccess('update', 'Produit', $produit->id, $avant, $produit->fresh()->toArray());

        return response()->json([
            'message' => 'Produit mis à jour.',
            'data'    => $produit->fresh()->load(['categorie', 'variantes']),
        ]);
    }

    /**
     * DELETE /entreprise/produits/{id}
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $produit = Produit::where('entreprise_id', $request->user()->entreprise_id)->findOrFail($id);

        $avant = $produit->toArray();
        $produit->update(['actif' => false]);

        static::logSuccess('delete', 'Produit', $produit->id, $avant, $produit->fresh()->toArray());

        return response()->json(['message' => 'Produit désactivé.']);
    }

    /**
     * POST /entreprise/produits/{id}/photo
     * Upload/remplacement de la photo.
     */
    public function uploadPhoto(Request $request, int $id): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $produit = Produit::where('entreprise_id', $entrepriseId)->findOrFail($id);

        $request->validate([
            'photo' => 'required|image|mimes:jpeg,png,jpg,webp|max:2048', // max 2MB
        ]);

        // Supprimer l'ancienne photo si elle existe
        if ($produit->photo) {
            $oldPath = str_replace(url('/storage'), 'public', $produit->photo);
            Storage::delete($oldPath);
        }

        // Enregistrer la nouvelle photo
        $file = $request->file('photo');
        $filename = $produit->id . '_' . time() . '.' . $file->getClientOriginalExtension();
        $path = $file->storeAs("public/produits/{$entrepriseId}", $filename);

        // Enregistrer l'URL complète
        $url = asset(Storage::url($path));
        
        $avant = $produit->toArray();
        $produit->update(['photo' => $url]);

        static::logSuccess('update_photo', 'Produit', $produit->id, $avant, $produit->fresh()->toArray());

        return response()->json([
            'message' => 'Photo produit enregistrée.',
            'url'     => $url
        ]);
    }
}
