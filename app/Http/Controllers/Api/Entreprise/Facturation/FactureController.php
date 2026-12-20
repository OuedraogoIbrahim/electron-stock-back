<?php

namespace App\Http\Controllers\Api\Entreprise\Facturation;

use App\Http\Controllers\Controller;
use App\Models\Facture;
use App\Models\Configuration;
use App\Rules\ExisteDansEntreprise;
use App\Services\NumerotationService;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Pail\ValueObjects\Origin\Console;

class FactureController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    public function __construct(private NumerotationService $numerotation) {}

    public function index(Request $request): JsonResponse
    {
        $query = Facture::where('entreprise_id', $request->user()->entreprise_id)
            ->with(['client', 'vente', 'lignes', 'paiements', 'user'])
            ->orderByDesc('created_at');

        if ($request->filled('statut')) {
            $query->where('statut', $request->string('statut'));
        }

        if ($request->filled('client_id')) {
            $query->where('client_id', $request->integer('client_id'));
        }

        if ($request->filled('search')) {
            $query->where('numero', 'like', '%' . $request->string('search') . '%');
        }

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        $paginator = $query->paginate(15);
        
        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ]
        ]);
    }

    public function sync(Request $request): JsonResponse
    {
        // Endpoint pour la synchronisation (sans pagination)
        $query = Facture::where('entreprise_id', $request->user()->entreprise_id)
            ->with(['client:id,nom', 'vente:id,numero', 'lignes', 'paiements'])
            ->orderByDesc('created_at');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $facture = Facture::where('entreprise_id', $request->user()->entreprise_id)
            ->with(['client', 'vente', 'lignes', 'paiements', 'user'])
            ->find($id);
        
        if (!$facture) {
            return response()->json(['message' => 'Facture non trouvée'], 404);
        }

        return response()->json(['data' => $facture]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_local' => 'nullable|string|max:64',
            'vente_id' => ['required', new ExisteDansEntreprise('ventes')],
            'date_echeance' => 'nullable|date',
            'notes' => 'nullable|string',
            'conditions_paiement' => 'nullable|string',
        ]);

        // Rejeu d'un item de synchronisation : la facture existe déjà.
        if ($existante = $this->trouverParIdLocal(Facture::class, $validated['id_local'] ?? null, ['entreprise_id' => $request->user()->entreprise_id])) {
            return response()->json([
                'message' => 'Facture déjà créée (rejeu de synchronisation).',
                'idempotent' => true,
                'data' => $existante->load('lignes'),
            ]);
        }

        $vente = \App\Models\Vente::with('lignes')->find($validated['vente_id']);
        
        if (!$vente) {
            return response()->json(['message' => 'Vente non trouvée'], 404);
        }

        if ($vente->entreprise_id !== $request->user()->entreprise_id) {
            return response()->json(['message' => 'Accès non autorisé à cette vente'], 403);
        }

        // Vérifier si une facture existe déjà pour cette vente
        $existingFacture = Facture::where('entreprise_id', $request->user()->entreprise_id)
            ->where('vente_id', $vente->id)
            ->first();
        if ($existingFacture) {
            return response()->json(['message' => 'Une facture existe déjà pour cette vente', 'data' => $existingFacture], 409);
        }

        // Reprendre les montants exacts HT / TVA / TTC calculés sur la vente
        $sousTotal = (float) ($vente->sous_total ?? $vente->lignes->sum('total_ligne'));
        $tva       = (float) ($vente->tva_montant ?? 0);
        $totalTTC  = (float) $vente->total;
        $totalHT   = (float) ($vente->total_ht > 0 ? $vente->total_ht : max(0, round($totalTTC - $tva, 2)));

        // Facture + lignes dans une seule transaction : la réservation du numéro
        // est annulée avec le reste si la création échoue (séquence sans trou).
        $facture = DB::transaction(function () use ($request, $vente, $validated, $sousTotal, $totalHT, $tva, $totalTTC) {
            $facture = Facture::create([
                'entreprise_id' => $request->user()->entreprise_id,
                'id_local' => $validated['id_local'] ?? null,
                'vente_id' => $vente->id,
                'numero' => $this->numerotation->suivant($request->user()->entreprise_id, 'facture'),
                'date_emission' => now(),
                'date_echeance' => $validated['date_echeance'] ?? null,
                'statut' => 'envoyee',
                'client_comptant' => !$vente->client_id,
                'client_id' => $vente->client_id,
                'sous_total' => $sousTotal,
                'remise_globale_type' => $vente->remise_globale_type,
                'remise_globale_valeur' => $vente->remise_globale_valeur,
                'total_ht' => $totalHT,
                'tva' => $tva,
                'total_ttc' => $totalTTC,
                'statut_paiement' => $vente->statut_paiement,
                'montant_paye' => $vente->montant_paye,
                'notes' => $validated['notes'] ?? null,
                'conditions_paiement' => $validated['conditions_paiement'] ?? null,
                'user_id' => $request->user()->id,
            ]);

            // Créer automatiquement les lignes de facture depuis les lignes de vente
            foreach ($vente->lignes as $ligneVente) {
                $facture->lignes()->create([
                    'entreprise_id' => $request->user()->entreprise_id,
                    'produit_id' => $ligneVente->produit_id,
                    'variante_id' => $ligneVente->variante_id,
                    'designation' => $ligneVente->produit->nom ?? 'Produit #' . $ligneVente->produit_id,
                    'quantite' => $ligneVente->quantite,
                    'prix_unitaire' => $ligneVente->prix_unitaire,
                    'remise_type' => $ligneVente->remise_type,
                    'remise_valeur' => $ligneVente->remise_valeur,
                    'total_ligne' => $ligneVente->total_ligne,
                ]);
            }

            return $facture;
        });

        static::logSuccess('create', 'Facture', $facture->id, null, $facture->toArray());

        return response()->json([
            'message' => 'Facture créée avec succès.',
            'data' => $facture->load('lignes'),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $facture = Facture::where('entreprise_id', $request->user()->entreprise_id)->find($id);
        
        if (!$facture) {
            return response()->json(['message' => 'Facture non trouvée'], 404);
        }

        $validated = $request->validate([
            'date_echeance' => 'nullable|date',
            'statut' => 'string|in:brouillon,envoyee,payee,annulee',
            'statut_paiement' => 'string|in:payee,partielle,impayee',
            'montant_paye' => 'numeric',
            'notes' => 'nullable|string',
            'conditions_paiement' => 'nullable|string',
        ]);

        $oldData = $facture->toArray();
        $facture->update($validated);

        static::logSuccess('update', 'Facture', $facture->id, $oldData, $facture->toArray());

        return response()->json([
            'message' => 'Facture mise à jour.',
            'data' => $facture,
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $facture = Facture::where('entreprise_id', $request->user()->entreprise_id)->find($id);
        
        if (!$facture) {
            return response()->json(['message' => 'Facture non trouvée'], 404);
        }

        $oldData = $facture->toArray();
        $facture->delete();

        static::logSuccess('delete', 'Facture', $id, $oldData, null);

        return response()->json(['message' => 'Facture supprimée.']);
    }

    public function getNextNumero(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->numerotation->apercu($request->user()->entreprise_id, 'facture'),
        ]);
    }

    public function getByVenteId(Request $request, int $venteId): JsonResponse
    {
        $factures = Facture::where('entreprise_id', $request->user()->entreprise_id)
            ->where('vente_id', $venteId)
            ->get();
        
        return response()->json(['data' => $factures]);
    }

    public function getByClientId(Request $request, int $clientId): JsonResponse
    {
        $factures = Facture::where('entreprise_id', $request->user()->entreprise_id)
            ->where('client_id', $clientId)
            ->get();

        return response()->json(['data' => $factures]);
    }

    public function storePaiement(Request $request, int $id): JsonResponse
    {
        $facture = Facture::where('entreprise_id', $request->user()->entreprise_id)->find($id);
        
        if (!$facture) {
            return response()->json(['message' => 'Facture non trouvée'], 404);
        }

        // `entreprise_id` n'est **pas** validé ici : le client n'a pas à le fournir.
        // Il était exigé puis systématiquement écrasé quelques lignes plus bas par
        // celui du porteur du token (B5) — le garder n'aurait servi qu'à laisser
        // croire que la valeur envoyée compte.
        $validated = $request->validate([
            'mode_paiement' => 'required|string',
            'montant' => 'required|numeric',
            'compte_tresorerie_id' => [
                'nullable',
                'integer',
                new ExisteDansEntreprise('comptes_tresorerie'),
            ],
            'reference' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        $compteTresorerieId = $validated['compte_tresorerie_id'] ?? null;
        unset($validated['compte_tresorerie_id']);

        $validated['facture_id'] = $id;
        $validated['entreprise_id'] = $request->user()->entreprise_id;
        $validated['user_id'] = $request->user()->id;

        $paiement = DB::transaction(function () use ($facture, $validated, $compteTresorerieId) {
            $factureVerrouillee = Facture::whereKey($facture->id)->lockForUpdate()->firstOrFail();

            $ventePaye = (float) ($factureVerrouillee->vente?->montant_paye ?? 0);
            $paiementsAvant = (float) $factureVerrouillee->paiements()->sum('montant');
            $dejaPaye = max(
                (float) $factureVerrouillee->montant_paye,
                round($ventePaye + $paiementsAvant, 2),
            );

            $paiement = \App\Models\PaiementFacture::create($validated);

            $nouveauMontantPaye = min(
                round((float) $factureVerrouillee->total_ttc, 2),
                round($dejaPaye + (float) $paiement->montant, 2),
            );

            $statutPaiement = match (true) {
                $nouveauMontantPaye >= round((float) $factureVerrouillee->total_ttc, 2) => 'payee',
                $nouveauMontantPaye > 0 => 'partielle',
                default => 'impayee',
            };

            $factureVerrouillee->update([
                'montant_paye' => $nouveauMontantPaye,
                'statut_paiement' => $statutPaiement,
            ]);

            app(\App\Services\TresorerieService::class)->enregistrerPourPaiementFacture(
                $factureVerrouillee,
                $paiement,
                $compteTresorerieId,
            );

            return $paiement;
        });

        return response()->json(['data' => $paiement], 201);
    }
}
