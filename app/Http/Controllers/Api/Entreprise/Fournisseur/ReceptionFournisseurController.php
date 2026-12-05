<?php

namespace App\Http\Controllers\Api\Entreprise\Fournisseur;

use App\Http\Controllers\Controller;
use App\Models\Produit;
use App\Models\ReceptionFournisseur;
use App\Models\RetourFournisseur;
use App\Rules\ExisteDansEntreprise;
use App\Services\ReceptionFournisseurService;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Carbon\CarbonImmutable;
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
            $query->whereRaw('COALESCE(updated_at, created_at) >= ?', [$request->string('updated_since')]);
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
            'total_reste' => (float) $totalsQuery->selectRaw('COALESCE(SUM('.ReceptionFournisseur::SOLDE_RESTANT_SQL.'), 0) AS dette')->value('dette'),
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
            'tva_montant'         => 'nullable|numeric|min:0',
            'lignes'               => 'required|array|min:1',
            'lignes.*.produit_id'  => ['required', 'integer', new ExisteDansEntreprise('produits')],
            'lignes.*.variante_id' => ['nullable', 'integer', new ExisteDansEntreprise('variantes_produits')],
            'lignes.*.quantite'    => 'required|integer|min:1',
            'lignes.*.prix_achat_unitaire' => 'required|numeric|min:0',
            'lignes.*.taux_tva'    => 'nullable|numeric|min:0|max:100',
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
            'id'                => $reception->id,
            'reference_facture' => $reception->reference_facture,
            'total_ht'          => $reception->total_ht,
            'tva_montant'       => $reception->tva_montant,
            'taux_tva_appliques' => $reception->taux_tva_appliques,
            'montant_total'     => $reception->montant_total,
            'statut_paiement'   => $reception->statut_paiement,
            'montant_paye'      => $reception->montant_paye,
        ];
    }

    public function sync(Request $request): JsonResponse
    {
        $donnees = $request->validate(['updated_since' => 'sometimes|date']);
        // Endpoint pour la synchronisation (sans pagination)
        $query = ReceptionFournisseur::where('entreprise_id', $request->user()->entreprise_id)
            ->with([
                'fournisseur:id,nom',
                'entrepot:id,nom',
                'user:id,nom,prenom',
            ])
            ->orderByDesc('created_at');

        if (isset($donnees['updated_since'])) {
            $depuis = CarbonImmutable::parse($donnees['updated_since'])->setTimezone(config('app.timezone'))->toDateTimeString();
            $query->whereRaw('COALESCE(updated_at, created_at) >= ?', [$depuis]);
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
                'retours' => fn ($query) => $query->orderByDesc('date_avoir')->orderByDesc('id'),
                'retours.lignes:id,retour_fournisseur_id,ligne_reception_fournisseur_id,quantite',
                'retours.utilisations' => fn ($query) => $query->orderByDesc('date_operation')->orderByDesc('id'),
                'retours.utilisations.reception:id,reference_facture,montant_total,montant_paye,montant_avoirs_imputes',
                'retours.utilisations.compte:id,libelle',
                'imputationsAvoirs' => fn ($query) => $query->addSelect([
                    'numero_avoir' => RetourFournisseur::select('numero')->whereColumn('retours_fournisseur.id', 'utilisations_avoir_fournisseur.retour_fournisseur_id'),
                ])->orderByDesc('date_operation')->orderByDesc('id'),
                'paiements',
                'fournisseur:id,nom,telephone,email',
                'entrepot:id,nom',
                'user:id,nom,prenom',
            ])
            ->with(['lignes' => fn ($query) => $query->with(['produit:id,nom', 'variante:id,nom'])
                ->withSum('lignesRetour as quantite_retournee', 'quantite')->orderBy('id')])
            ->findOrFail($id);

        return response()->json(['data' => $reception]);
    }

    public function ajouterPaiement(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'montant'              => 'required|numeric|decimal:0,2|min:0.01',
            'mode_paiement'        => 'required|in:especes,mobile_money,carte,virement',
            'compte_tresorerie_id' => ['nullable', 'integer', new ExisteDansEntreprise('comptes_tresorerie')],
            'date_paiement'        => 'required|date|before_or_equal:today',
            'reference'            => 'nullable|string|max:150',
        ]);

        $reception = ReceptionFournisseur::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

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
