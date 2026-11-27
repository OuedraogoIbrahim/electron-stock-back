<?php

namespace App\Http\Controllers\Api\Entreprise\Fournisseur;

use App\Http\Controllers\Controller;
use App\Models\Produit;
use App\Models\ReceptionFournisseur;
use App\Rules\ExisteDansEntreprise;
use App\Services\ReceptionFournisseurService;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;


class ReceptionFournisseurController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    public function __construct(private ReceptionFournisseurService $receptionService) {}

    public function index(Request $request): JsonResponse
    {
        $query = ReceptionFournisseur::where('entreprise_id', $request->user()->entreprise_id)
            ->with([
                'fournisseur:id,nom',
                'entrepot:id,nom',
                'user:id,nom,prenom',
            ])
            ->orderByDesc('created_at');

        if ($request->filled('fournisseur_id')) {
            $query->where('fournisseur_id', $request->integer('fournisseur_id'));
        }
        if ($request->filled('statut_paiement')) {
            $query->where('statut_paiement', $request->string('statut_paiement'));
        }
        if ($request->filled('date_debut')) {
            $query->whereDate('created_at', '>=', $request->string('date_debut'));
        }
        if ($request->filled('date_fin')) {
            $query->whereDate('created_at', '<=', $request->string('date_fin'));
        }
        if ($request->filled('updated_since')) {
            $query->where('created_at', '>=', $request->string('updated_since'));
        }

        // Calculer les totaux globaux (indépendamment de la pagination mais avec les filtres)
        $totalsQuery = ReceptionFournisseur::where('entreprise_id', $request->user()->entreprise_id);
        if ($request->filled('fournisseur_id')) {
            $totalsQuery->where('fournisseur_id', $request->integer('fournisseur_id'));
        }
        if ($request->filled('statut_paiement')) {
            $totalsQuery->where('statut_paiement', $request->string('statut_paiement'));
        }
        if ($request->filled('date_debut')) {
            $totalsQuery->whereDate('created_at', '>=', $request->string('date_debut'));
        }
        if ($request->filled('date_fin')) {
            $totalsQuery->whereDate('created_at', '<=', $request->string('date_fin'));
        }

        $totals = [
            'total_commande' => (float) $totalsQuery->sum('montant_total'),
            'total_paye' => (float) $totalsQuery->sum('montant_paye'),
            'total_reste' => (float) ($totalsQuery->sum('montant_total') - $totalsQuery->sum('montant_paye')),
        ];
        return response()->json([
            'data' => $query->paginate(20),
            'totals' => $totals,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_local'            => 'nullable|string|max:64',
            'fournisseur_id'      => ['required', 'integer', new ExisteDansEntreprise('fournisseurs')],
            'entrepot_id'          => ['required', 'integer', new ExisteDansEntreprise('entrepots')],
            'reference_facture'    => 'nullable|string|max:150',
            'remise'              => 'nullable|numeric|min:0',
            'lignes'               => 'required|array|min:1',
            'lignes.*.produit_id'  => ['required', 'integer', new ExisteDansEntreprise('produits')],
            'lignes.*.variante_id' => ['nullable', 'integer', new ExisteDansEntreprise('variantes_produits')],
            'lignes.*.quantite'    => 'required|integer|min:1',
            'lignes.*.prix_achat_unitaire' => 'required|numeric|min:0',
        ]);

        // Vérifier que les produits avec variantes ont bien une variante_id
        foreach ($validated['lignes'] as $ligne) {
            $produit = Produit::find($ligne['produit_id']);
            if ($produit && $produit->a_variantes && empty($ligne['variante_id'])) {
                return response()->json([
                    'message' => 'Le produit a des variantes mais aucune variante n\'est spécifiée.',
                    'errors' => ['lignes' => 'Variante requise pour le produit ' . $produit->nom],
                ], 403);
            }
        }

        $validated['entreprise_id'] = $request->user()->entreprise_id;
        $validated['user_id'] = $request->user()->id;

        // Idempotence : un rejeu créerait une seconde entrée de stock.
        [$reception, $rejeu] = $this->creerIdempotent(
            ReceptionFournisseur::class,
            $validated['id_local'] ?? null,
            ['entreprise_id' => $validated['entreprise_id']],
            fn () => $this->receptionService->creer($validated),
        );

        if ($rejeu) {
            return response()->json([
                'message'    => 'Réception déjà enregistrée (rejeu de synchronisation).',
                'idempotent' => true,
                'data'       => $this->resumeReception($reception),
            ]);
        }

        static::logSuccess('create', 'ReceptionFournisseur', $reception->id, null, $reception->toArray());

        return response()->json([
            'message' => 'Réception enregistrée.',
            'data'    => $this->resumeReception($reception),
        ], 201);
    }

    /** @return array<string, mixed> */
    private function resumeReception(ReceptionFournisseur $reception): array
    {
        return [
            'id'              => $reception->id,
            'reference_facture' => $reception->reference_facture,
            'montant_total'   => $reception->montant_total,
            'statut_paiement' => $reception->statut_paiement,
            'montant_paye'    => $reception->montant_paye,
        ];
    }

    public function sync(Request $request): JsonResponse
    {
        // Endpoint pour la synchronisation (sans pagination)
        $query = ReceptionFournisseur::where('entreprise_id', $request->user()->entreprise_id)
            ->with([
                'fournisseur:id,nom',
                'entrepot:id,nom',
                'user:id,nom,prenom',
            ])
            ->orderByDesc('created_at');

        if ($request->filled('updated_since')) {
            $query->where('created_at', '>=', $request->string('updated_since'));
        }

        return response()->json([
            'data' => $query->get(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $reception = ReceptionFournisseur::where('entreprise_id', $request->user()->entreprise_id)
            ->with([
                'mouvements.produit:id,nom,code_barre',
                'mouvements.variante:id,nom',
                'paiements',
                'fournisseur:id,nom,telephone,email',
                'entrepot:id,nom',
                'user:id,nom,prenom',
            ])
            ->findOrFail($id);

        return response()->json(['data' => $reception]);
    }

    public function ajouterPaiement(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'montant'       => 'required|numeric|min:0.01',
            'mode_paiement' => 'required|in:especes,mobile_money,carte,virement',
            'date_paiement' => 'required|date|before_or_equal:today',
            'reference'     => 'nullable|string|max:150',
        ]);

        $reception = ReceptionFournisseur::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        // Vérifier que le montant ne dépasse pas le solde restant
        $soldeRestant = $reception->montant_total - $reception->montant_paye;
        if ($validated['montant'] > $soldeRestant) {
            return response()->json([
                'message' => 'Le montant du paiement dépasse le solde restant dû.',
                'errors' => ['montant' => 'Montant maximum : ' . $soldeRestant],
            ], 422);
        }

        $paiement = $this->receptionService->enregistrerPaiement($reception, array_merge($validated, [
            'user_id' => $request->user()->id,
        ]));

        static::logSuccess('create', 'PaiementDetteFournisseur', $paiement->id, null, $paiement->toArray());

        return response()->json([
            'message' => 'Paiement enregistré.',
            'data'    => $paiement,
        ], 201);
    }
}
