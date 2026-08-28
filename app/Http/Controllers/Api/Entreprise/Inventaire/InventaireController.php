<?php

namespace App\Http\Controllers\Api\Entreprise\Inventaire;

use App\Exceptions\InventaireDejaActifException;
use App\Http\Controllers\Controller;
use App\Http\Requests\OuvrirInventaireRequest;
use App\Http\Requests\SaisirComptageRequest;
use App\Models\Inventaire;
use App\Models\LigneInventaire;
use App\Services\InventaireService;
use App\Services\MouvementStockService;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventaireController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    public function __construct(
        private InventaireService    $service,
        private MouvementStockService $mouvementService,
    ) {}

    // ── Helpers de formatage ──────────────────────────────────────────────────

    private function formatInventaire(Inventaire $inventaire, bool $avecLignes = false): array
    {
        $data = [
            'id'             => $inventaire->id,
            'entrepot_id'    => $inventaire->entrepot_id,
            'categorie_id'   => $inventaire->categorie_id,
            'statut'         => $inventaire->statut,
            'user_id'        => $inventaire->user_id,
            'date_ouverture' => $inventaire->date_ouverture?->toIso8601String(),
            'date_cloture'   => $inventaire->date_cloture?->toIso8601String(),
            'created_at'     => $inventaire->created_at?->toIso8601String(),
            'updated_at'     => $inventaire->updated_at?->toIso8601String(),
            'entrepot'       => $inventaire->relationLoaded('entrepot')  ? $inventaire->entrepot  : null,
            'categorie'      => $inventaire->relationLoaded('categorie') ? $inventaire->categorie : null,
            'user'           => $inventaire->relationLoaded('user')      ? ['id' => $inventaire->user?->id, 'name' => trim(($inventaire->user?->nom ?? '') . ' ' . ($inventaire->user?->prenom ?? ''))] : null,
        ];

        if ($avecLignes && $inventaire->relationLoaded('lignes')) {
            $data['lignes'] = $inventaire->lignes->map(fn ($l) => $this->formatLigne($l))->values();
        }

        return $data;
    }

    private function formatLigne(LigneInventaire $ligne): array
    {
        return [
            'id'                            => $ligne->id,
            'produit_id'                    => $ligne->produit_id,
            'variante_id'                   => $ligne->variante_id,
            'quantite_theorique_ouverture'  => $ligne->quantite_theorique_ouverture,
            'quantite_comptee'              => $ligne->quantite_comptee,
            'ecart_confirme'                => $ligne->ecart_confirme,
            'user_id'                       => $ligne->user_id,
            'compte_le'                     => $ligne->compte_le?->toIso8601String(),
            'updated_at'                    => $ligne->updated_at?->toIso8601String(),
            'produit'                       => $ligne->relationLoaded('produit') ? [
                'id'          => $ligne->produit?->id,
                'nom'         => $ligne->produit?->nom,
                'code_barre'  => $ligne->produit?->code_barre,
            ] : null,
            'variante'                      => $ligne->relationLoaded('variante') ? (
                $ligne->variante ? ['id' => $ligne->variante->id, 'nom' => $ligne->variante->nom] : null
            ) : null,
        ];
    }

    // ── Endpoints ─────────────────────────────────────────────────────────────

    /**
     * GET /entreprise/inventaires
     * Liste paginée des inventaires, filtrable par statut et entrepot_id.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasPermission('inventaire.view')) {
            return response()->json(['message' => 'Action non autorisée.'], 403);
        }

        $query = Inventaire::with(['entrepot:id,nom', 'categorie:id,nom', 'user:id,nom,prenom'])
            ->where('entreprise_id', $user->entreprise_id)
            ->orderByDesc('date_ouverture');

        if ($request->filled('statut')) {
            $query->where('statut', $request->string('statut'));
        }
        if ($request->filled('entrepot_id')) {
            $query->where('entrepot_id', $request->integer('entrepot_id'));
        }

        $inventaires = $query->paginate(20);

        return response()->json([
            'data'  => $inventaires->getCollection()->map(fn ($i) => $this->formatInventaire($i)),
            'meta'  => [
                'current_page'  => $inventaires->currentPage(),
                'last_page'     => $inventaires->lastPage(),
                'per_page'      => $inventaires->perPage(),
                'total'         => $inventaires->total(),
            ],
        ]);
    }

    /**
     * GET /entreprise/inventaires/{id}
     * Détail d'un inventaire avec ses lignes.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasPermission('inventaire.view')) {
            return response()->json(['message' => 'Action non autorisée.'], 403);
        }

        $inventaire = Inventaire::with([
            'entrepot:id,nom',
            'categorie:id,nom',
            'user:id,nom,prenom',
            'lignes',
            'lignes.produit:id,nom,code_barre',
            'lignes.variante:id,nom',
        ])
            ->where('entreprise_id', $user->entreprise_id)
            ->findOrFail($id);

        return response()->json([
            'data'   => $this->formatInventaire($inventaire, true),
            'seuil_alerte_ecart' => $this->service->getSeuilEcart($user->entreprise_id),
        ]);
    }

    /**
     * POST /entreprise/inventaires
     * Ouvre une nouvelle session d'inventaire.
     */
    public function store(OuvrirInventaireRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasPermission('inventaire.create')) {
            return response()->json(['message' => 'Action non autorisée.'], 403);
        }

        // Rejeu d'un item de synchronisation : l'inventaire a déjà été ouvert.
        // Vérifié avant l'appel au service, qui sinon lèverait
        // InventaireDejaActifException (409) sur un simple rejeu.
        if ($existant = $this->trouverParIdLocal(Inventaire::class, $request->input('id_local'), ['entreprise_id' => $user->entreprise_id])) {
            return response()->json([
                'idempotent' => true,
                'data'       => $this->formatInventaire($existant, true),
            ]);
        }

        try {
            $inventaire = $this->service->ouvrir(
                entrepriseId: $user->entreprise_id,
                entrepotId:   $request->integer('entrepot_id'),
                categorieId:  $request->input('categorie_id'),
                userId:       $user->id,
                idLocal:      $request->input('id_local'),
            );
        } catch (InventaireDejaActifException $e) {
            return response()->json([
                'message'             => $e->getMessage(),
                'inventaire_existant' => $this->formatInventaire($e->inventaireExistant->load(['entrepot:id,nom'])),
            ], 409);
        }

        self::logSuccess('create', 'Inventaire', $inventaire->id);

        return response()->json(['data' => $this->formatInventaire($inventaire, true)], 201);
    }

    /**
     * PUT /entreprise/inventaires/{id}/lignes/{ligne}
     * Saisit ou corrige le comptage d'une ligne.
     */
    public function updateLigne(SaisirComptageRequest $request, int $id, LigneInventaire $ligne): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasPermission('inventaire.create')) {
            return response()->json(['message' => 'Action non autorisée.'], 403);
        }

        // Vérifier que la ligne appartient bien à cet inventaire et à cette entreprise
        $inventaire = Inventaire::where('entreprise_id', $user->entreprise_id)->findOrFail($id);
        if ($ligne->inventaire_id !== $inventaire->id) {
            return response()->json(['message' => 'Cette ligne n\'appartient pas à cet inventaire.'], 403);
        }

        if (! $inventaire->estModifiable()) {
            return response()->json(['message' => "L'inventaire n'est plus modifiable (statut : {$inventaire->statut})."], 422);
        }

        $ligne = $this->service->saisirComptage(
            ligne:           $ligne,
            quantiteComptee: $request->integer('quantite_comptee'),
            userId:          $user->id,
            ecartConfirme:   $request->boolean('ecart_confirme'),
        );

        return response()->json(['data' => $this->formatLigne($ligne)]);
    }

    /**
     * POST /entreprise/inventaires/{id}/terminer
     * Passe le statut à "termine" (comptage fini, en attente de validation).
     */
    public function terminer(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasPermission('inventaire.create')) {
            return response()->json(['message' => 'Action non autorisée.'], 403);
        }

        $inventaire = Inventaire::where('entreprise_id', $user->entreprise_id)->findOrFail($id);

        try {
            $inventaire = $this->service->terminer($inventaire);
        } catch (\LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        self::logSuccess('terminer', 'Inventaire', $inventaire->id);

        return response()->json([
            'message' => 'Inventaire terminé. Il est maintenant en attente de validation.',
            'data'    => $this->formatInventaire($inventaire),
        ]);
    }

    /**
     * POST /entreprise/inventaires/{id}/valider
     * Génère les ajustements et clôture définitivement l'inventaire.
     */
    public function valider(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasPermission('inventaire.valider')) {
            return response()->json(['message' => 'Action non autorisée — seuls les administrateurs peuvent valider un inventaire.'], 403);
        }

        $inventaire = Inventaire::with('lignes')->where('entreprise_id', $user->entreprise_id)->findOrFail($id);

        try {
            $inventaire = $this->service->valider($inventaire, $this->mouvementService);
        } catch (\LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        self::logSuccess('valider', 'Inventaire', $inventaire->id);

        return response()->json([
            'message' => 'Inventaire validé. Les ajustements de stock ont été générés.',
            'data'    => $this->formatInventaire($inventaire),
        ]);
    }

    /**
     * POST /entreprise/inventaires/{id}/annuler
     * Annule la session — aucun ajustement généré.
     */
    public function annuler(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasPermission('inventaire.create')) {
            return response()->json(['message' => 'Action non autorisée.'], 403);
        }

        $inventaire = Inventaire::where('entreprise_id', $user->entreprise_id)->findOrFail($id);

        try {
            $inventaire = $this->service->annuler($inventaire);
        } catch (\LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        self::logSuccess('annuler', 'Inventaire', $inventaire->id);

        return response()->json([
            'message' => 'Inventaire annulé.',
            'data'    => $this->formatInventaire($inventaire),
        ]);
    }
}
