<?php

namespace App\Http\Controllers\Api\Entreprise\Finance;

use App\Http\Controllers\Controller;
use App\Models\Depense;
use App\Rules\ExisteDansEntreprise;
use App\Services\DepenseService;
use App\Services\TresorerieService;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DepenseController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    public function __construct(
        private DepenseService $depenseService,
        private TresorerieService $tresorerieService,
    ) {}

    /**
     * GET /entreprise/depenses
     */
    public function index(Request $request): JsonResponse
    {
        $filtre = $request->validate(['justificatif' => 'sometimes|in:avec,sans'])['justificatif'] ?? null;
        $query = Depense::where('entreprise_id', $request->user()->entreprise_id)
            ->with(['categorie:id,nom,code_syscohada', 'fournisseur:id,nom', 'user:id,nom,prenom'])
            ->orderByDesc('date_depense')
            ->orderByDesc('id');

        if ($filtre === 'avec') {
            $query->has('justificatif');
        } elseif ($filtre === 'sans') {
            $query->doesntHave('justificatif');
        }

        if ($request->filled('categorie_depense_id')) {
            $query->where('categorie_depense_id', $request->integer('categorie_depense_id'));
        }

        if ($request->filled('statut')) {
            $query->where('statut', $request->string('statut'));
        }

        if ($request->filled('mode_paiement')) {
            $query->where('mode_paiement', $request->string('mode_paiement'));
        }

        if ($request->filled('date_debut')) {
            $query->whereDate('date_depense', '>=', $request->string('date_debut'));
        }

        if ($request->filled('date_fin')) {
            $query->whereDate('date_depense', '<=', $request->string('date_fin'));
        }

        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->where(function ($q) use ($search) {
                $q->where('libelle', 'like', "%{$search}%")
                    ->orWhere('numero', 'like', "%{$search}%")
                    ->orWhereHas('categorie', fn ($categorie) => $categorie->where('nom', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        $totalFiltre = (float) (clone $query)->where('statut', '!=', 'annulee')->sum('montant_ttc');
        $parStatut = (clone $query)->reorder()->whereIn('statut', ['payee', 'validee'])
            ->selectRaw('statut, COUNT(*) AS nombre, SUM(montant_ttc) AS montant')->groupBy('statut')->get()->keyBy('statut');
        $payees = (float) ($parStatut->get('payee')->montant ?? 0);
        $aPayer = (float) ($parStatut->get('validee')->montant ?? 0);
        $nbImpayees = (int) ($parStatut->get('validee')->nombre ?? 0);
        $paginator = $query->withExists('justificatif')->paginate($request->integer('per_page', 20));

        return response()->json([
            'data'        => $paginator->items(),
            'total_montant_ttc' => $totalFiltre,
            'statistiques' => [
                'total' => $payees + $aPayer,
                'payees' => $payees,
                'aPayer' => $aPayer,
                'nbImpayees' => $nbImpayees,
                'count' => (int) ($parStatut->get('payee')->nombre ?? 0) + $nbImpayees,
            ],
            'meta'        => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * GET /entreprise/depenses/sync
     */
    public function sync(Request $request): JsonResponse
    {
        $query = Depense::where('entreprise_id', $request->user()->entreprise_id)
            ->with(['categorie:id,nom,code_syscohada', 'fournisseur:id,nom'])
            ->orderByDesc('id');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        return response()->json(['data' => $query->get()]);
    }

    /**
     * POST /entreprise/depenses
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_local'             => 'nullable|string|max:64',
            'date_depense'         => 'required|date',
            'categorie_depense_id' => ['required', 'integer', new ExisteDansEntreprise('categories_depense')],
            'fournisseur_id'       => ['nullable', 'integer', new ExisteDansEntreprise('fournisseurs')],
            'libelle'              => 'required|string|max:255',
            'montant_ht'           => 'required|numeric|min:0.01',
            'tva_montant'          => 'nullable|numeric|min:0',
            'montant_ttc'          => 'nullable|numeric|min:0.01',
            'mode_paiement'        => 'required|in:especes,mobile_money,carte,virement,cheque,credit',
            'compte_tresorerie_id' => ['nullable', 'integer', new ExisteDansEntreprise('comptes_tresorerie')],
            'statut'               => 'sometimes|in:brouillon,validee,payee',
            'notes'                => 'nullable|string|max:2000',
        ]);

        $entrepriseId = $request->user()->entreprise_id;
        $userId       = $request->user()->id;

        [$depense, $rejeu] = $this->creerIdempotent(
            Depense::class,
            $validated['id_local'] ?? null,
            ['entreprise_id' => $entrepriseId],
            fn () => $this->depenseService->creer(array_merge($validated, [
                'entreprise_id' => $entrepriseId,
                'user_id'       => $userId,
            ]))
        );

        if ($rejeu) {
            return response()->json([
                'message'    => 'Dépense déjà enregistrée (rejeu de synchronisation).',
                'idempotent' => true,
                'data'       => $depense->load(['categorie:id,nom,code_syscohada', 'fournisseur:id,nom']),
            ]);
        }

        static::logSuccess('create', 'Depense', $depense->id, null, $depense->toArray());

        return response()->json([
            'message' => 'Dépense enregistrée avec succès.',
            'data'    => $depense,
        ], 201);
    }

    /**
     * GET /entreprise/depenses/{id}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $depense = Depense::where('entreprise_id', $request->user()->entreprise_id)
            ->with(['categorie', 'fournisseur', 'user:id,nom,prenom'])
            ->findOrFail($id);

        return response()->json(['data' => $depense]);
    }

    /**
     * PUT /entreprise/depenses/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $depense = Depense::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        if ($depense->statut === 'annulee') {
            return response()->json(['message' => 'Une dépense annulée ne peut plus être modifiée.'], 409);
        }

        $validated = $request->validate([
            'date_depense'         => 'sometimes|date',
            'categorie_depense_id' => ['sometimes', 'integer', new ExisteDansEntreprise('categories_depense')],
            'fournisseur_id'       => ['sometimes', 'nullable', 'integer', new ExisteDansEntreprise('fournisseurs')],
            'libelle'              => 'sometimes|string|max:255',
            'montant_ht'           => 'sometimes|numeric|min:0.01',
            'tva_montant'          => 'sometimes|nullable|numeric|min:0',
            'mode_paiement'        => 'sometimes|in:especes,mobile_money,carte,virement,cheque,credit',
            'compte_tresorerie_id' => ['sometimes', 'nullable', 'integer', new ExisteDansEntreprise('comptes_tresorerie')],
            'statut'               => 'sometimes|in:brouillon,validee,payee',
            'notes'                => 'sometimes|nullable|string|max:2000',
        ]);

        $avant = $depense->toArray();

        if (isset($validated['montant_ht']) || array_key_exists('tva_montant', $validated)) {
            $ht  = isset($validated['montant_ht']) ? (float) $validated['montant_ht'] : (float) $depense->montant_ht;
            $tva = array_key_exists('tva_montant', $validated) ? (float) ($validated['tva_montant'] ?? 0) : (float) $depense->tva_montant;
            $validated['montant_ttc'] = round($ht + $tva, 2);
        }

        $compteId = $validated['compte_tresorerie_id'] ?? null;
        unset($validated['compte_tresorerie_id']);

        $depense->update($validated);
        $this->tresorerieService->synchroniserPourDepense($depense->fresh(), $compteId);

        static::logSuccess('update', 'Depense', $depense->id, $avant, $depense->fresh()->toArray());

        return response()->json([
            'message' => 'Dépense mise à jour.',
            'data'    => $depense->fresh(['categorie:id,nom,code_syscohada', 'fournisseur:id,nom']),
        ]);
    }

    /**
     * DELETE /entreprise/depenses/{id}
     * Annule la dépense (soft cancel logique pour conserver la piste d'audit).
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $depense = Depense::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        if ($depense->statut === 'annulee') {
            return response()->json(['message' => 'Cette dépense est déjà annulée.']);
        }

        $avant = $depense->toArray();
        $depense->update(['statut' => 'annulee']);
        $this->tresorerieService->synchroniserPourDepense($depense->fresh());

        static::logSuccess('delete', 'Depense', $depense->id, $avant, $depense->fresh()->toArray());

        return response()->json(['message' => 'Dépense annulée.']);
    }
}
