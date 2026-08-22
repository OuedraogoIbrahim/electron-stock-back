<?php

namespace App\Http\Controllers\Api\Entreprise\Vente;

use App\Http\Controllers\Controller;
use App\Models\Vente;
use App\Services\VenteService;
use App\Traits\Auditable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VenteController extends Controller
{
    use Auditable;

    public function __construct(private VenteService $venteService) {}

    public function index(Request $request): JsonResponse
    {
        $query = Vente::where('entreprise_id', $request->user()->entreprise_id)
            ->with([
                'client:id,nom',
                'entrepot:id,nom',
                'user:id,nom,prenom',
                'venteOrigine:id,numero',
                'avoirs:id,numero,vente_origine_id,total,created_at',
            ])
            ->orderByDesc('created_at');

        if ($request->filled('client_id')) {
            $query->where('client_id', $request->integer('client_id'));
        }
        if ($request->filled('statut_paiement')) {
            $query->where('statut_paiement', $request->string('statut_paiement'));
        }
        if ($request->filled('entrepot_id')) {
            $query->where('entrepot_id', $request->integer('entrepot_id'));
        }
        if ($request->filled('date_debut')) {
            $query->whereDate('created_at', '>=', $request->string('date_debut'));
        }
        if ($request->filled('date_fin')) {
            $query->whereDate('created_at', '<=', $request->string('date_fin'));
        }
        if ($request->filled('type')) {
            $query->where('type', $request->string('type'));
        }

        // Calculer les totaux globaux (indépendamment de la pagination mais avec les filtres)
        // Séparer les totaux pour les ventes et les avoirs
        $totalsQueryVentes = Vente::where('entreprise_id', $request->user()->entreprise_id)
            ->where('type', 'vente');
        if ($request->filled('client_id')) {
            $totalsQueryVentes->where('client_id', $request->integer('client_id'));
        }
        if ($request->filled('statut_paiement')) {
            $totalsQueryVentes->where('statut_paiement', $request->string('statut_paiement'));
        }
        if ($request->filled('entrepot_id')) {
            $totalsQueryVentes->where('entrepot_id', $request->integer('entrepot_id'));
        }
        if ($request->filled('date_debut')) {
            $totalsQueryVentes->whereDate('created_at', '>=', $request->string('date_debut'));
        }
        if ($request->filled('date_fin')) {
            $totalsQueryVentes->whereDate('created_at', '<=', $request->string('date_fin'));
        }

        $totalsQueryAvoirs = Vente::where('entreprise_id', $request->user()->entreprise_id)
            ->where('type', 'avoir');
        if ($request->filled('client_id')) {
            $totalsQueryAvoirs->where('client_id', $request->integer('client_id'));
        }
        if ($request->filled('statut_paiement')) {
            $totalsQueryAvoirs->where('statut_paiement', $request->string('statut_paiement'));
        }
        if ($request->filled('entrepot_id')) {
            $totalsQueryAvoirs->where('entrepot_id', $request->integer('entrepot_id'));
        }
        if ($request->filled('date_debut')) {
            $totalsQueryAvoirs->whereDate('created_at', '>=', $request->string('date_debut'));
        }
        if ($request->filled('date_fin')) {
            $totalsQueryAvoirs->whereDate('created_at', '<=', $request->string('date_fin'));
        }

        $totals = [
            'total_vente' => (float) $totalsQueryVentes->sum('total'),
            'total_paye' => (float) $totalsQueryVentes->sum('montant_paye'),
            'total_reste' => (float) ($totalsQueryVentes->sum('total') - $totalsQueryVentes->sum('montant_paye')),
            'total_avoir' => (float) $totalsQueryAvoirs->sum('total'),
        ];

        return response()->json([
            'data' => $query->paginate(20),
            'totals' => $totals,
        ]);
    }

    public function sync(Request $request): JsonResponse
    {
        // Endpoint pour la synchronisation complète (sans pagination)
        $query = Vente::where('entreprise_id', $request->user()->entreprise_id)
            ->with(['client:id,nom', 'entrepot:id,nom', 'user:id,nom,prenom'])
            ->orderByDesc('created_at')
            ->get(); // get() au lieu de paginate() pour récupérer toutes les données

        return response()->json(['data' => $query]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'entrepot_id'           => 'required|integer|exists:entrepots,id',
            'client_id'             => 'nullable|integer|exists:clients,id',
            'session_caisse_id'     => 'nullable|integer|exists:sessions_caisse,id',
            'remise_globale_type'   => 'nullable|in:montant,pourcentage',
            'remise_globale_valeur' => 'nullable|numeric|min:0',
            'lignes'                => 'required|array|min:1',
            'lignes.*.produit_id'   => 'required|integer|exists:produits,id',
            'lignes.*.variante_id'  => 'nullable|integer|exists:variantes_produits,id',
            'lignes.*.quantite'     => 'required|integer|min:1',
            'lignes.*.prix_unitaire'=> 'required|numeric|min:0',
            'lignes.*.remise_type'  => 'nullable|in:montant,pourcentage',
            'lignes.*.remise_valeur'=> 'nullable|numeric|min:0',
            'lignes.*.lot_id'      => 'nullable|integer|exists:stock_lots,id',
            'paiements'             => 'nullable|array',
            'paiements.*.mode_paiement' => 'required_with:paiements|in:especes,mobile_money,carte,virement,credit',
            'paiements.*.montant'   => 'required_with:paiements|numeric|min:0',
            'paiements.*.recu_de'   => 'nullable|numeric|min:0',
            'paiements.*.rendu'     => 'nullable|numeric|min:0',
        ]);

        $validated['entreprise_id'] = $request->user()->entreprise_id;
        $validated['user_id'] = $request->user()->id;

        $vente = $this->venteService->creer($validated);

        static::logSuccess('create', 'Vente', $vente->id, null, $vente->toArray());

        return response()->json([
            'message' => 'Vente enregistrée.',
            'data'    => [
                'id'               => $vente->id,
                'numero'           => $vente->numero,
                'total'            => $vente->total,
                'statut_paiement'  => $vente->statut_paiement,
                'montant_paye'     => $vente->montant_paye,
            ],
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $vente = Vente::where('entreprise_id', $request->user()->entreprise_id)
            ->with([
                'lignes.produit:id,nom,code_barre',
                'lignes.variante:id,nom',
                'paiements',
                'client:id,nom,telephone,email',
                'entrepot:id,nom',
                'user:id,nom,prenom',
                'venteOrigine:id,numero',
                'avoirs:id,numero,vente_origine_id,total,created_at',
            ])
            ->findOrFail($id);

        return response()->json(['data' => $vente]);
    }

    public function ajouterPaiement(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'mode_paiement' => 'required|in:especes,mobile_money,carte,virement,credit',
            'montant'       => 'required|numeric|min:0.01',
            'recu_de'       => 'nullable|numeric|min:0',
            'rendu'         => 'nullable|numeric|min:0',
        ]);

        $vente = Vente::where('entreprise_id', $request->user()->entreprise_id)
            ->where('type', 'vente')
            ->findOrFail($id);

        $paiement = $this->venteService->enregistrerPaiement($vente, array_merge($validated, [
            'user_id' => $request->user()->id,
        ]));

        return response()->json([
            'message' => 'Paiement enregistré.',
            'data'    => $paiement,
        ], 201);
    }

    public function creerAvoir(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'lignes'               => 'required|array|min:1',
            'lignes.*.produit_id'  => 'required|integer|exists:produits,id',
            'lignes.*.variante_id' => 'nullable|integer|exists:variantes_produits,id',
            'lignes.*.quantite'    => 'required|integer|min:1',
            'lignes.*.prix_unitaire'=> 'required|numeric|min:0',
        ]);

        $venteOrigine = Vente::where('entreprise_id', $request->user()->entreprise_id)
            ->where('type', 'vente')
            ->findOrFail($id);

        $avoir = $this->venteService->creerAvoir(
            $venteOrigine,
            $validated['lignes'],
            $request->user()->id
        );

        static::logSuccess('create', 'Vente', $avoir->id, null, $avoir->toArray());

        return response()->json([
            'message' => 'Avoir créé.',
            'data'    => $avoir,
        ], 201);
    }

    public function recu(Request $request, int $id): JsonResponse
    {
        $vente = Vente::where('entreprise_id', $request->user()->entreprise_id)
            ->with([
                'lignes.produit:id,nom',
                'lignes.variante:id,nom',
                'paiements',
                'client:id,nom',
                'entrepot:id,nom',
                'user:id,nom,prenom',
            ])
            ->findOrFail($id);

        return response()->json([
            'data' => [
                'vente'      => $vente,
                'entreprise' => $request->user()->entreprise->only(['id', 'nom']),
            ],
        ]);
    }
}
