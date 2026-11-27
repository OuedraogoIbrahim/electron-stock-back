<?php

namespace App\Http\Controllers\Api\Entreprise\MouvementStock;

use App\Http\Controllers\Controller;
use App\Http\Requests\MouvementStockRequest;
use App\Models\MouvementStock;
use App\Services\MouvementStockService;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MouvementStockController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    public function __construct(private MouvementStockService $service)
    {
    }

    /**
     * POST /entreprise/mouvements-stock
     *
     * Point d'entrée unique pour tous les types de mouvements (entrée, sortie, transfert, ajustement).
     * Le champ `type` détermine le comportement côté service.
     */
    public function store(MouvementStockRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasPermission('stock.create')) {
            return response()->json(['message' => 'Action non autorisée.'], 403);
        }

        $data = array_merge($request->validated(), [
            'entreprise_id' => $user->entreprise_id,
            'user_id'       => $user->id,
        ]);

        // Idempotence : sans cette garde, le rejeu d'un item de la file offline
        // appliquerait le mouvement une seconde fois au stock.
        [$mouvement, $rejeu] = $this->creerIdempotent(
            MouvementStock::class,
            $data['id_local'] ?? null,
            ['entreprise_id' => $user->entreprise_id],
            fn () => $this->service->appliquer($data),
        );

        if ($rejeu) {
            return response()->json([
                'message'    => 'Mouvement déjà enregistré (rejeu de synchronisation).',
                'idempotent' => true,
                'data'       => $this->resumeMouvement($mouvement),
            ]);
        }

        self::logSuccess('create', 'MouvementStock', $mouvement->id, null, [
            'type'      => $mouvement->type,
            'quantite'  => $mouvement->quantite,
            'produit_id' => $mouvement->produit_id,
            'entrepot_id' => $mouvement->entrepot_id,
        ]);

        return response()->json([
            'message' => 'Mouvement de stock enregistré.',
            'data'    => $this->resumeMouvement($mouvement),
        ], 201);
    }

    /** @return array<string, mixed> */
    private function resumeMouvement(MouvementStock $mouvement): array
    {
        return [
            'id'                       => $mouvement->id,
            'type'                     => $mouvement->type,
            'produit_id'               => $mouvement->produit_id,
            'variante_id'              => $mouvement->variante_id,
            'entrepot_id'              => $mouvement->entrepot_id,
            'entrepot_destination_id'  => $mouvement->entrepot_destination_id,
            'quantite'                 => $mouvement->quantite,
            'sens'                     => $mouvement->sens,
            'prix_achat_unitaire'      => $mouvement->prix_achat_unitaire,
            'cout_moyen_pondere_apres' => $mouvement->cout_moyen_pondere_apres,
            'motif'                    => $mouvement->motif,
            'source_type'              => $mouvement->source_type,
            'user_id'                  => $mouvement->user_id,
            'created_at'               => $mouvement->created_at?->toIso8601String(),
        ];
    }

    /**
     * GET /entreprise/mouvements-stock
     *
     * Historique paginé et filtrable pour l'écran de traçabilité.
     * Filtres : produit_id, entrepot_id, type, date_debut, date_fin, user_id
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasPermission('stock.view')) {
            return response()->json(['message' => 'Action non autorisée.'], 403);
        }

        $query = MouvementStock::where('entreprise_id', $user->entreprise_id)
            ->with([
                'produit:id,nom,code_barre',
                'variante:id,nom',
                'entrepot:id,nom',
                'entrepotDestination:id,nom',
                'user:id,prenom,nom',
            ]);

        // Filtres optionnels
        if ($request->filled('produit_id')) {
            $query->where('produit_id', $request->integer('produit_id'));
        }

        if ($request->filled('entrepot_id')) {
            $query->where(function ($q) use ($request) {
                $q->where('entrepot_id', $request->integer('entrepot_id'))
                  ->orWhere('entrepot_destination_id', $request->integer('entrepot_id'));
            });
        }

        if ($request->filled('type')) {
            $query->where('type', $request->input('type'));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->filled('date_debut')) {
            $query->where('created_at', '>=', $request->input('date_debut'));
        }

        if ($request->filled('date_fin')) {
            $query->where('created_at', '<=', $request->input('date_fin') . ' 23:59:59');
        }

        if ($request->filled('updated_since')) {
            $query->where('created_at', '>=', $request->string('updated_since'));
        }

        $mouvements = $query->orderBy('created_at', 'desc')->paginate(20);

        return response()->json($mouvements);
    }

    /**
     * GET /entreprise/mouvements-stock/sync
     *
     * Endpoint pour la synchronisation complète (sans pagination)
     */
    public function sync(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasPermission('stock.view')) {
            return response()->json(['message' => 'Action non autorisée.'], 403);
        }

        $query = MouvementStock::where('entreprise_id', $user->entreprise_id)
            ->with([
                'produit:id,nom,code_barre',
                'variante:id,nom',
                'entrepot:id,nom',
                'entrepotDestination:id,nom',
                'user:id,prenom,nom',
            ])
            ->orderBy('created_at', 'desc');

        if ($request->filled('updated_since')) {
            $query->where('created_at', '>=', $request->string('updated_since'));
        }

        $mouvements = $query->get(); // get() au lieu de paginate() pour récupérer toutes les données

        return response()->json(['data' => $mouvements]);
    }

    /**
     * GET /entreprise/mouvements-stock/{id}
     *
     * Détail complet d'un mouvement avec toutes ses relations.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasPermission('stock.view')) {
            return response()->json(['message' => 'Action non autorisée.'], 403);
        }

        $mouvement = MouvementStock::where('entreprise_id', $user->entreprise_id)
            ->with([
                'produit:id,nom,code_barre,a_variantes',
                'variante:id,nom',
                'entrepot:id,nom,ville',
                'entrepotDestination:id,nom,ville',
                'user:id,name',
            ])
            ->findOrFail($id);

        return response()->json(['data' => $mouvement]);
    }
}
