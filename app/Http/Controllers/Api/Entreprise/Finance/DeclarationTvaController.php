<?php

namespace App\Http\Controllers\Api\Entreprise\Finance;

use App\Http\Controllers\Controller;
use App\Models\DeclarationTva;
use App\Rules\ExisteDansEntreprise;
use App\Services\TvaService;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeclarationTvaController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    public function __construct(
        private TvaService $tvaService,
    ) {}

    /**
     * GET /entreprise/declarations-tva
     */
    public function index(Request $request): JsonResponse
    {
        $query = DeclarationTva::where('entreprise_id', $request->user()->entreprise_id)
            ->with(['compteTresorerie:id,libelle,type', 'user:id,nom,prenom'])
            ->orderByDesc('periode_debut')
            ->orderByDesc('id');

        if ($request->filled('statut')) {
            $query->where('statut', $request->string('statut'));
        }

        $paginator = $query->paginate($request->integer('per_page', 20));

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * GET /entreprise/declarations-tva/sync
     */
    public function sync(Request $request): JsonResponse
    {
        $query = DeclarationTva::where('entreprise_id', $request->user()->entreprise_id)
            ->orderByDesc('id');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        return response()->json(['data' => $query->get()]);
    }

    /**
     * GET /entreprise/declarations-tva/calculer?periode_debut=...&periode_fin=...
     * Aperçu en temps réel des montants TVA 443 / 445 / 444 sur la période.
     */
    public function calculer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'periode_debut'        => 'sometimes|date',
            'periode_fin'          => 'sometimes|date',
            'credit_tva_anterieur' => 'nullable|numeric|min:0',
        ]);

        $debut = isset($validated['periode_debut'])
            ? Carbon::parse($validated['periode_debut'])
            : now()->startOfMonth();
        $fin = isset($validated['periode_fin'])
            ? Carbon::parse($validated['periode_fin'])
            : now()->endOfMonth();

        $calcul = $this->tvaService->calculerPeriode(
            $request->user()->entreprise_id,
            $debut,
            $fin,
            isset($validated['credit_tva_anterieur']) ? (float) $validated['credit_tva_anterieur'] : null
        );

        return response()->json(['data' => $calcul]);
    }

    /**
     * POST /entreprise/declarations-tva
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_local'             => 'nullable|string|max:64',
            'periode_debut'        => 'required|date',
            'periode_fin'          => 'required|date',
            'credit_tva_anterieur' => 'nullable|numeric|min:0',
            'statut'               => 'sometimes|in:brouillon,declaree',
            'date_declaration'     => 'nullable|date',
            'notes'                => 'nullable|string|max:2000',
        ]);

        $entrepriseId = $request->user()->entreprise_id;
        $userId       = $request->user()->id;

        [$declaration, $rejeu] = $this->creerIdempotent(
            DeclarationTva::class,
            $validated['id_local'] ?? null,
            ['entreprise_id' => $entrepriseId],
            fn () => $this->tvaService->creerDeclaration($entrepriseId, $userId, $validated)
        );

        if ($rejeu) {
            return response()->json([
                'message'    => 'Déclaration TVA déjà créée.',
                'idempotent' => true,
                'data'       => $declaration,
            ]);
        }

        static::logSuccess('create', 'DeclarationTva', $declaration->id, null, $declaration->toArray());

        return response()->json([
            'message' => 'Déclaration TVA générée.',
            'data'    => $declaration,
        ], 201);
    }

    /**
     * POST /entreprise/declarations-tva/{id}/declarer
     */
    public function declarer(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'date_declaration' => 'nullable|date',
        ]);

        $declaration = DeclarationTva::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        $avant = $declaration->toArray();
        $declaration = $this->tvaService->declarer($declaration, $validated['date_declaration'] ?? null);

        static::logSuccess('update', 'DeclarationTva', $declaration->id, $avant, $declaration->toArray());

        return response()->json([
            'message' => 'Déclaration marquée comme déposée.',
            'data'    => $declaration,
        ]);
    }

    /**
     * POST /entreprise/declarations-tva/{id}/payer
     */
    public function payer(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'mode_paiement'        => 'required|in:especes,mobile_money,carte,virement,cheque',
            'compte_tresorerie_id' => ['nullable', 'integer', new ExisteDansEntreprise('comptes_tresorerie')],
            'date_paiement'        => 'nullable|date',
        ]);

        $declaration = DeclarationTva::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        $avant = $declaration->toArray();
        $declaration = $this->tvaService->payer($declaration, $request->user()->id, $validated);

        static::logSuccess('update', 'DeclarationTva', $declaration->id, $avant, $declaration->toArray());

        return response()->json([
            'message' => 'Paiement de la TVA enregistré.',
            'data'    => $declaration,
        ]);
    }

    /**
     * DELETE /entreprise/declarations-tva/{id}
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $declaration = DeclarationTva::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        if ($declaration->statut !== 'brouillon') {
            return response()->json([
                'message' => 'Seule une déclaration en brouillon peut être supprimée.',
            ], 409);
        }

        $avant = $declaration->toArray();
        $declaration->delete();
        static::logSuccess('delete', 'DeclarationTva', $id, $avant, null);

        return response()->json(['message' => 'Déclaration supprimée.']);
    }
}
