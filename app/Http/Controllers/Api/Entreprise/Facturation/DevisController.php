<?php

namespace App\Http\Controllers\Api\Entreprise\Facturation;

use App\Http\Controllers\Controller;
use App\Models\Devis;
use App\Models\Facture;
use App\Models\Configuration;
use App\Traits\Auditable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DevisController extends Controller
{
    use Auditable;

    public function index(Request $request): JsonResponse
    {
        $query = Devis::query();

        // Filtrer par entreprise_id si l'utilisateur en a un
        if ($request->user()->entreprise_id) {
            $query->where('entreprise_id', $request->user()->entreprise_id);
        }

        $query->with(['client', 'facture', 'lignes', 'user'])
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

        return response()->json(['data' => $query->paginate(50)->items()]);
    }

    public function sync(Request $request): JsonResponse
    {
        // Endpoint pour la synchronisation complète (sans pagination)
        $query = Devis::query();

        if ($request->user()->entreprise_id) {
            $query->where('entreprise_id', $request->user()->entreprise_id);
        }

        $query->with(['client', 'facture', 'lignes', 'user'])
            ->orderByDesc('created_at')
            ->get(); // get() au lieu de paginate() pour récupérer toutes les données

        return response()->json(['data' => $query]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $devis = Devis::where('entreprise_id', $request->user()->entreprise_id)
            ->with(['client', 'facture', 'lignes', 'user'])
            ->find($id);
        
        if (!$devis) {
            return response()->json(['message' => 'Devis non trouvé'], 404);
        }

        return response()->json(['data' => $devis]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'numero' => 'required|string|unique:devis',
            'date_emission' => 'required|date',
            'date_validite' => 'required|date',
            'statut' => 'string|in:brouillon,envoye,accepte,refuse,expire,transforme',
            'client_comptant' => 'boolean',
            'client_id' => 'nullable|exists:clients,id',
            'facture_id' => 'nullable|exists:factures,id',
            'sous_total' => 'numeric',
            'remise_globale_type' => 'nullable|string',
            'remise_globale_valeur' => 'nullable|numeric',
            'total_ht' => 'numeric',
            'tva' => 'numeric',
            'total_ttc' => 'numeric',
            'notes' => 'nullable|string',
            'conditions_paiement' => 'nullable|string',
            'lignes' => 'array',
            'lignes.*.produit_id' => 'required|integer|min:1',
            'lignes.*.variante_id' => 'nullable|integer|min:1',
            'lignes.*.designation' => 'required|string',
            'lignes.*.quantite' => 'required|numeric|min:1',
            'lignes.*.prix_unitaire' => 'required|numeric|min:0',
            'lignes.*.remise_type' => 'nullable|string',
            'lignes.*.remise_valeur' => 'nullable|numeric',
        ]);

        $validated['entreprise_id'] = $request->user()->entreprise_id;
        $validated['user_id'] = $request->user()->id;

        $devis = Devis::create($validated);

        // Recharger le devis avec les lignes pour s'assurer qu'elles sont bien créées
        $devis->load('lignes');

        // Créer les lignes de devis
        if ($request->has('lignes') && is_array($request->input('lignes'))) {
            foreach ($request->input('lignes') as $ligneData) {
                $devis->lignes()->create([
                    'produit_id' => $ligneData['produit_id'],
                    'variante_id' => $ligneData['variante_id'] ?? null,
                    'designation' => $ligneData['designation'],
                    'quantite' => $ligneData['quantite'],
                    'prix_unitaire' => $ligneData['prix_unitaire'],
                    'remise_type' => $ligneData['remise_type'] ?? null,
                    'remise_valeur' => $ligneData['remise_valeur'] ?? null,
                    'total_ligne' => $ligneData['quantite'] * $ligneData['prix_unitaire'],
                ]);
            }
        }

        static::logSuccess('create', 'Devis', $devis->id, null, $devis->toArray());

        return response()->json([
            'message' => 'Devis créé.',
            'data' => $devis->load('lignes'),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $devis = Devis::where('entreprise_id', $request->user()->entreprise_id)->find($id);
        
        if (!$devis) {
            return response()->json(['message' => 'Devis non trouvé'], 404);
        }

        $validated = $request->validate([
            'statut' => 'string|in:brouillon,envoye,accepte,refuse,expire,transforme',
            'notes' => 'nullable|string',
            'conditions_paiement' => 'nullable|string',
        ]);

        $oldData = $devis->toArray();
        $devis->update($validated);

        static::logSuccess('update', 'Devis', $devis->id, $oldData, $devis->toArray());

        return response()->json([
            'message' => 'Devis mis à jour.',
            'data' => $devis,
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $devis = Devis::where('entreprise_id', $request->user()->entreprise_id)->find($id);
        
        if (!$devis) {
            return response()->json(['message' => 'Devis non trouvé'], 404);
        }

        $oldData = $devis->toArray();
        $devis->delete();

        static::logSuccess('delete', 'Devis', $id, $oldData, null);

        return response()->json(['message' => 'Devis supprimé.']);
    }

    public function getNextNumero(Request $request): JsonResponse
    {
        $config = Configuration::where('entreprise_id', $request->user()->entreprise_id)->first();
        $prefixe = $config->prefixe_numero_devis ?? 'DEV';
        $mois = date('Ym');

        $dernierNumero = Devis::where('entreprise_id', $request->user()->entreprise_id)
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

    public function getByClientId(Request $request, int $clientId): JsonResponse
    {
        $devis = Devis::where('entreprise_id', $request->user()->entreprise_id)
            ->where('client_id', $clientId)
            ->get();

        return response()->json(['data' => $devis]);
    }

    public function convertirEnFacture(Request $request, int $id): JsonResponse
    {
        $devis = Devis::where('entreprise_id', $request->user()->entreprise_id)
            ->with('lignes')
            ->find($id);

        if (!$devis) {
            return response()->json(['message' => 'Devis non trouvé'], 404);
        }

        if ($devis->statut === 'transforme') {
            return response()->json(['message' => 'Le devis a déjà été converti en facture'], 400);
        }


        DB::beginTransaction();
        try {
            // Générer le numéro de facture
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
            
            $numero = "$prefixe-$mois-" . str_pad($nouveauNumero, 4, '0', STR_PAD_LEFT);

            // Créer la facture
            $facture = Facture::create([
                'numero' => $numero,
                'date_emission' => now(),
                'date_echeance' => $devis->date_validite,
                'statut' => 'envoyee',
                'client_comptant' => $devis->client_comptant,
                'client_id' => $devis->client_id,
                'entreprise_id' => $request->user()->entreprise_id,
                'sous_total' => $devis->sous_total,
                'remise_globale_type' => $devis->remise_globale_type,
                'remise_globale_valeur' => $devis->remise_globale_valeur,
                'total_ht' => $devis->total_ht,
                'tva' => $devis->tva,
                'total_ttc' => $devis->total_ttc,
                'statut_paiement' => 'impayee',
                'montant_paye' => 0,
                'notes' => $devis->notes,
                'conditions_paiement' => $devis->conditions_paiement,
                'user_id' => $request->user()->id,
            ]);

            // Copier les lignes
            foreach ($devis->lignes as $ligneDevis) {
                $facture->lignes()->create([
                    'produit_id' => $ligneDevis->produit_id,
                    'variante_id' => $ligneDevis->variante_id,
                    'designation' => $ligneDevis->designation,
                    'quantite' => $ligneDevis->quantite,
                    'prix_unitaire' => $ligneDevis->prix_unitaire,
                    'remise_type' => $ligneDevis->remise_type,
                    'remise_valeur' => $ligneDevis->remise_valeur,
                    'total_ligne' => $ligneDevis->total_ligne,
                ]);
            }

            // Marquer le devis comme transformé
            $oldData = $devis->toArray();
            $devis->statut = 'transforme';
            $devis->facture_id = $facture->id;
            $devis->save();

            static::logSuccess('create', 'Facture', $facture->id, null, $facture->toArray());
            static::logSuccess('update', 'Devis', $devis->id, $oldData, $devis->toArray());

            DB::commit();

            return response()->json([
                'message' => 'Devis converti en facture avec succès',
                'data' => $facture->load('lignes'),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erreur lors de la conversion'], 500);
        }
    }
}
