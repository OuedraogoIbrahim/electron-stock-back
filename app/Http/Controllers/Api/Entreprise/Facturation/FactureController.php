<?php

namespace App\Http\Controllers\Api\Entreprise\Facturation;

use App\Http\Controllers\Controller;
use App\Models\Facture;
use App\Models\Configuration;
use App\Traits\Auditable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FactureController extends Controller
{
    use Auditable;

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
            'vente_id' => 'required|exists:ventes,id',
            'date_echeance' => 'nullable|date',
            'notes' => 'nullable|string',
            'conditions_paiement' => 'nullable|string',
        ]);

        $vente = \App\Models\Vente::with('lignes')->find($validated['vente_id']);
        
        if (!$vente) {
            return response()->json(['message' => 'Vente non trouvée'], 404);
        }

        if ($vente->entreprise_id !== $request->user()->entreprise_id) {
            return response()->json(['message' => 'Accès non autorisé à cette vente'], 403);
        }

        // Vérifier si une facture existe déjà pour cette vente
        $existingFacture = Facture::where('vente_id', $vente->id)->first();
        if ($existingFacture) {
            return response()->json(['message' => 'Une facture existe déjà pour cette vente', 'data' => $existingFacture], 409);
        }

        // Générer le numéro de facture
        $config = \App\Models\Configuration::where('entreprise_id', $request->user()->entreprise_id)->first();
        $prefixe = $config->prefixe_numero_facture ?? 'FAC';
        $mois = date('Ym');
        
        $dernierNumero = Facture::where('entreprise_id', $request->user()->entreprise_id)
            ->where('numero', 'like', "$prefixe-$mois-%")
            ->orderBy('numero', 'desc')
            ->first();
        
        if ($dernierNumero) {
            $numeroPart = explode('-', $dernierNumero->numero)[2];
            $nouveauNumero = (int)$numeroPart + 1;
        } else {
            $nouveauNumero = 1;
        }
        
        $numero = "$prefixe-$mois-" . str_pad($nouveauNumero, 4, '0', STR_PAD_LEFT);

        // Calculer les totaux depuis les lignes de vente
        $sousTotal = $vente->lignes->sum('total_ligne');
        $remiseGlobale = $vente->remise_globale_valeur ?? 0;
        $totalHT = $sousTotal - $remiseGlobale;
        $tva = 0; // Pour l'instant TVA à 0
        $totalTTC = $totalHT + $tva;

        // Créer la facture
        $facture = Facture::create([
            'entreprise_id' => $request->user()->entreprise_id,
            'vente_id' => $vente->id,
            'numero' => $numero,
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
        $config = Configuration::where('entreprise_id', $request->user()->entreprise_id)->first();
        $prefixe = $config->prefixe_numero_facture ?? 'FAC';
        $mois = date('Ym');
        
        $dernierNumero = Facture::where('entreprise_id', $request->user()->entreprise_id)
            ->where('numero', 'like', "$prefixe-$mois-%")
            ->orderBy('numero', 'desc')
            ->first();
        
        if ($dernierNumero) {
            $numeroPart = explode('-', $dernierNumero->numero)[2];
            $nouveauNumero = (int)$numeroPart + 1;
        } else {
            $nouveauNumero = 1;
        }
        
        return response()->json(['data' => "$prefixe-$mois-" . str_pad($nouveauNumero, 4, '0', STR_PAD_LEFT)]);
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

    public function storeLigne(Request $request, int $id): JsonResponse
    {
        $facture = Facture::where('entreprise_id', $request->user()->entreprise_id)->find($id);
        
        if (!$facture) {
            return response()->json(['message' => 'Facture non trouvée'], 404);
        }

        $validated = $request->validate([
            'entreprise_id' => 'required|exists:entreprises,id',
            'produit_id' => 'required|exists:produits,id',
            'variante_id' => 'nullable|exists:variantes,id',
            'designation' => 'required|string',
            'quantite' => 'required|numeric',
            'prix_unitaire' => 'required|numeric',
            'remise_type' => 'nullable|string',
            'remise_valeur' => 'nullable|numeric',
            'total_ligne' => 'required|numeric',
        ]);

        $validated['entreprise_id'] = $request->user()->entreprise_id;
        $ligne = $facture->lignes()->create($validated);

        return response()->json(['data' => $ligne], 201);
    }

    public function getLignes(Request $request, int $id): JsonResponse
    {
        $facture = Facture::where('entreprise_id', $request->user()->entreprise_id)->find($id);
        
        if (!$facture) {
            return response()->json(['message' => 'Facture non trouvée'], 404);
        }

        $lignes = $facture->lignes()->get();
        
        return response()->json(['data' => $lignes]);
    }

    public function storePaiement(Request $request, int $id): JsonResponse
    {
        $facture = Facture::where('entreprise_id', $request->user()->entreprise_id)->find($id);
        
        if (!$facture) {
            return response()->json(['message' => 'Facture non trouvée'], 404);
        }

        $validated = $request->validate([
            'entreprise_id' => 'required|exists:entreprises,id',
            'mode_paiement' => 'required|string',
            'montant' => 'required|numeric',
            'reference' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        $validated['facture_id'] = $id;
        $validated['entreprise_id'] = $request->user()->entreprise_id;
        $validated['user_id'] = $request->user()->id;

        $paiement = \App\Models\PaiementFacture::create($validated);

        return response()->json(['data' => $paiement], 201);
    }
}
