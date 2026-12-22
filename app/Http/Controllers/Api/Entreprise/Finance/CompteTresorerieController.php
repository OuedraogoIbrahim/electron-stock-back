<?php

namespace App\Http\Controllers\Api\Entreprise\Finance;

use App\Http\Controllers\Controller;
use App\Models\CompteTresorerie;
use App\Services\TresorerieService;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CompteTresorerieController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    public function __construct(
        private TresorerieService $tresorerieService,
    ) {}

    /**
     * GET /entreprise/comptes-tresorerie
     * Liste les comptes de trésorerie avec solde calculé en temps réel.
     */
    public function index(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $resultat = $this->tresorerieService->soldesParEntreprise($entrepriseId);

        return response()->json([
            'data'         => $resultat['comptes'],
            'solde_global' => $resultat['solde_global'],
        ]);
    }

    /**
     * GET /entreprise/comptes-tresorerie/options
     * Liste légère des comptes (sans soldes ni mouvements) pour les paiements
     * du POS, des ventes, des factures et des réceptions. Accessible aux plans
     * Pro et Business.
     */
    public function options(Request $request): JsonResponse
    {
        $query = CompteTresorerie::where('entreprise_id', $request->user()->entreprise_id)
            ->orderByDesc('est_defaut')
            ->orderBy('libelle');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        return response()->json([
            'data' => $query->get([
                'id',
                'id_local',
                'libelle',
                'type',
                'numero_compte',
                'solde_initial',
                'devise',
                'est_defaut',
                'actif',
                'created_at',
                'updated_at',
            ]),
        ]);
    }

    /**
     * GET /entreprise/comptes-tresorerie/sync
     */
    public function sync(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        if (! CompteTresorerie::where('entreprise_id', $entrepriseId)->exists()) {
            CompteTresorerie::creerComptesParDefaut($entrepriseId);
        }

        $query = CompteTresorerie::where('entreprise_id', $entrepriseId)->orderBy('id');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        return response()->json(['data' => $query->get()]);
    }

    /**
     * POST /entreprise/comptes-tresorerie
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_local'      => 'nullable|string|max:64',
            'libelle'       => 'required|string|max:120',
            'type'          => 'required|in:caisse,banque,mobile_money',
            'numero_compte' => 'nullable|string|max:80',
            'solde_initial' => 'nullable|numeric',
            'devise'        => 'sometimes|string|max:10',
            'est_defaut'    => 'sometimes|boolean',
            'actif'         => 'sometimes|boolean',
        ]);

        $entrepriseId = $request->user()->entreprise_id;

        [$compte, $rejeu] = $this->creerIdempotent(
            CompteTresorerie::class,
            $validated['id_local'] ?? null,
            ['entreprise_id' => $entrepriseId],
            function () use ($validated, $entrepriseId) {
                if (! empty($validated['est_defaut'])) {
                    CompteTresorerie::where('entreprise_id', $entrepriseId)
                        ->where('type', $validated['type'])
                        ->update(['est_defaut' => false]);
                }

                return CompteTresorerie::create([
                    'entreprise_id' => $entrepriseId,
                    'id_local'      => $validated['id_local'] ?? null,
                    'libelle'       => $validated['libelle'],
                    'type'          => $validated['type'],
                    'numero_compte' => $validated['numero_compte'] ?? null,
                    'solde_initial' => $validated['solde_initial'] ?? 0,
                    'devise'        => $validated['devise'] ?? 'XOF',
                    'est_defaut'    => $validated['est_defaut'] ?? false,
                    'actif'         => $validated['actif'] ?? true,
                ]);
            }
        );

        if ($rejeu) {
            return response()->json([
                'message'    => 'Compte déjà enregistré (rejeu de synchronisation).',
                'idempotent' => true,
                'data'       => $compte,
            ]);
        }

        static::logSuccess('create', 'CompteTresorerie', $compte->id, null, $compte->toArray());

        return response()->json([
            'message' => 'Compte de trésorerie créé.',
            'data'    => $compte,
        ], 201);
    }

    /**
     * PUT /entreprise/comptes-tresorerie/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $compte = CompteTresorerie::where('entreprise_id', $entrepriseId)->findOrFail($id);

        $validated = $request->validate([
            'libelle'       => 'sometimes|string|max:120',
            'type'          => 'sometimes|in:caisse,banque,mobile_money',
            'numero_compte' => 'sometimes|nullable|string|max:80',
            'solde_initial' => 'sometimes|numeric',
            'devise'        => 'sometimes|string|max:10',
            'est_defaut'    => 'sometimes|boolean',
            'actif'         => 'sometimes|boolean',
        ]);

        $avant = $compte->toArray();

        if (
            array_key_exists('solde_initial', $validated)
            && round((float) $validated['solde_initial'], 2) !== round((float) $compte->solde_initial, 2)
            && $compte->mouvements()->exists()
        ) {
            return response()->json([
                'message' => 'Le solde initial ne peut plus être modifié car des mouvements existent déjà sur ce compte. Enregistrez un mouvement manuel d\'ajustement.',
                'errors'  => [
                    'solde_initial' => ['Solde initial verrouillé après le premier mouvement.'],
                ],
            ], 422);
        }

        if (! empty($validated['est_defaut'])) {
            $typeCible = $validated['type'] ?? $compte->type;
            CompteTresorerie::where('entreprise_id', $entrepriseId)
                ->where('type', $typeCible)
                ->where('id', '!=', $compte->id)
                ->update(['est_defaut' => false]);
        }

        $compte->update($validated);

        static::logSuccess('update', 'CompteTresorerie', $compte->id, $avant, $compte->fresh()->toArray());

        return response()->json([
            'message' => 'Compte de trésorerie mis à jour.',
            'data'    => $compte->fresh(),
        ]);
    }

    /**
     * DELETE /entreprise/comptes-tresorerie/{id}
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $compte = CompteTresorerie::where('entreprise_id', $entrepriseId)->findOrFail($id);

        if ($compte->mouvements()->exists()) {
            $compte->update(['actif' => false, 'est_defaut' => false]);

            return response()->json(['message' => 'Compte désactivé (des mouvements y sont associés).']);
        }

        $avant = $compte->toArray();
        $compte->delete();
        static::logSuccess('delete', 'CompteTresorerie', $id, $avant, null);

        return response()->json(['message' => 'Compte supprimé.']);
    }
}
