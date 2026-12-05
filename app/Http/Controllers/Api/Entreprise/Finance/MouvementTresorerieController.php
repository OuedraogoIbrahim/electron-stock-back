<?php

namespace App\Http\Controllers\Api\Entreprise\Finance;

use App\Http\Controllers\Controller;
use App\Models\MouvementTresorerie;
use App\Rules\ExisteDansEntreprise;
use App\Services\TresorerieService;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MouvementTresorerieController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    public function __construct(
        private TresorerieService $tresorerieService,
    ) {}

    /**
     * GET /entreprise/mouvements-tresorerie
     */
    public function index(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;

        $query = MouvementTresorerie::where('entreprise_id', $entrepriseId)
            ->with(['compte:id,libelle,type', 'compteDestination:id,libelle,type', 'user:id,nom,prenom'])
            ->orderByDesc('date_mouvement')
            ->orderByDesc('id');

        if ($request->filled('compte_tresorerie_id')) {
            $query->where('compte_tresorerie_id', $request->integer('compte_tresorerie_id'));
        }

        if ($request->filled('sens')) {
            $query->where('sens', $request->string('sens'));
        }

        if ($request->filled('type_operation')) {
            $query->where('type_operation', $request->string('type_operation'));
        }

        if ($request->filled('date_debut')) {
            $query->whereDate('date_mouvement', '>=', $request->string('date_debut'));
        }

        if ($request->filled('date_fin')) {
            $query->whereDate('date_mouvement', '<=', $request->string('date_fin'));
        }

        if ($request->filled('search')) {
            $s = $request->string('search');
            $query->where(function ($q) use ($s) {
                $q->where('libelle', 'like', "%{$s}%")
                  ->orWhere('reference', 'like', "%{$s}%");
            });
        }

        $totalEntrees = (float) (clone $query)->where('sens', 'entree')->sum('montant');
        $totalSorties = (float) (clone $query)->where('sens', 'sortie')->sum('montant');
        $paginator    = $query->paginate($request->integer('per_page', 30));

        return response()->json([
            'data'          => $paginator->items(),
            'total_entrees' => round($totalEntrees, 2),
            'total_sorties' => round($totalSorties, 2),
            'solde_periode' => round($totalEntrees - $totalSorties, 2),
            'meta'          => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * GET /entreprise/mouvements-tresorerie/sync
     */
    public function sync(Request $request): JsonResponse
    {
        $query = MouvementTresorerie::where('entreprise_id', $request->user()->entreprise_id)
            ->orderByDesc('id');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        return response()->json(['data' => $query->get()]);
    }

    /**
     * POST /entreprise/mouvements-tresorerie
     * Enregistre un mouvement manuel (apport capital, emprunt, frais bancaire, etc.).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_local'             => 'nullable|string|max:64',
            'compte_tresorerie_id' => ['required', 'integer', new ExisteDansEntreprise('comptes_tresorerie')],
            'date_mouvement'       => 'required|date',
            'sens'                 => 'required|in:entree,sortie',
            'montant'              => 'required|numeric|min:0.01',
            'libelle'              => 'required|string|max:255',
            'type_operation'       => 'required|in:apport_capital,emprunt,remboursement_emprunt,frais_bancaire,autre,vente,achat,depense',
            'reference'            => 'nullable|string|max:100',
            'notes'                => 'nullable|string|max:2000',
        ]);

        $entrepriseId = $request->user()->entreprise_id;
        $userId       = $request->user()->id;

        [$mouvement, $rejeu] = $this->creerIdempotent(
            MouvementTresorerie::class,
            $validated['id_local'] ?? null,
            ['entreprise_id' => $entrepriseId],
            fn () => $this->tresorerieService->enregistrerMouvement(array_merge($validated, [
                'entreprise_id' => $entrepriseId,
                'user_id'       => $userId,
            ]))
        );

        if ($rejeu) {
            return response()->json([
                'message'    => 'Mouvement déjà enregistré (rejeu de synchronisation).',
                'idempotent' => true,
                'data'       => $mouvement->load(['compte:id,libelle,type']),
            ]);
        }

        static::logSuccess('create', 'MouvementTresorerie', $mouvement->id, null, $mouvement->toArray());

        return response()->json([
            'message' => 'Mouvement de trésorerie enregistré.',
            'data'    => $mouvement->load(['compte:id,libelle,type']),
        ], 201);
    }

    /**
     * POST /entreprise/mouvements-tresorerie/virement
     * Effectue un virement interne entre deux comptes de l'entreprise.
     */
    public function virement(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'compte_source_id'      => ['required', 'integer', new ExisteDansEntreprise('comptes_tresorerie')],
            'compte_destination_id' => ['required', 'integer', new ExisteDansEntreprise('comptes_tresorerie')],
            'montant'               => 'required|numeric|min:0.01',
            'date_mouvement'        => 'sometimes|date',
            'libelle'               => 'nullable|string|max:255',
            'reference'             => 'nullable|string|max:100',
            'notes'                 => 'nullable|string|max:2000',
        ]);

        $resultat = $this->tresorerieService->virementInterne(
            $request->user()->entreprise_id,
            $request->user()->id,
            $validated
        );

        static::logSuccess('create', 'MouvementTresorerie', $resultat['sortie']->id, null, $resultat['sortie']->toArray());

        return response()->json([
            'message' => 'Virement interne effectué.',
            'data'    => $resultat,
        ], 201);
    }

    /**
     * DELETE /entreprise/mouvements-tresorerie/{id}
     * Seuls les mouvements manuels (sans source_type automatique) peuvent être supprimés.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $mouvement = MouvementTresorerie::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        if ($mouvement->source_type !== null && $mouvement->source_type !== 'virement_interne') {
            return response()->json([
                'message' => 'Ce mouvement est lié automatiquement à une opération (' . $mouvement->source_type . ') et ne peut pas être supprimé ici.',
            ], 409);
        }

        $avant = $mouvement->toArray();

        if ($mouvement->source_type === 'virement_interne' && $mouvement->source_id) {
            MouvementTresorerie::where('entreprise_id', $request->user()->entreprise_id)
                ->where('id', $mouvement->source_id)
                ->delete();
        }

        $mouvement->delete();
        static::logSuccess('delete', 'MouvementTresorerie', $id, $avant, null);

        return response()->json(['message' => 'Mouvement supprimé.']);
    }
}
