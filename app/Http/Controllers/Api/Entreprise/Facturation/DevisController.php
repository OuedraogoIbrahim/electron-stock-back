<?php

namespace App\Http\Controllers\Api\Entreprise\Facturation;

use App\Http\Controllers\Controller;
use App\Models\Devis;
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

class DevisController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    public function __construct(private NumerotationService $numerotation) {}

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

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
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
            ->orderByDesc('created_at');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        $devis = $query->get();

        return response()->json(['data' => $devis]);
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
            'id_local' => 'nullable|string|max:64',
            'date_emission' => 'required|date',
            'date_validite' => 'required|date',
            'statut' => 'string|in:brouillon,envoye,accepte,refuse,expire,transforme',
            'client_comptant' => 'boolean',
            'client_id' => ['nullable', new ExisteDansEntreprise('clients')],
            'facture_id' => ['nullable', new ExisteDansEntreprise('factures')],
            'sous_total' => 'numeric',
            'remise_globale_type' => 'nullable|string',
            'remise_globale_valeur' => 'nullable|numeric',
            'total_ht' => 'numeric',
            'tva' => 'numeric',
            'total_ttc' => 'numeric',
            'notes' => 'nullable|string',
            'conditions_paiement' => 'nullable|string',
            'lignes' => 'array',
            // Ces deux références n'avaient **aucun** contrôle d'existence (`min:1` seul),
            // donc pas de `exists:` à remplacer : trouvé en traitant B4, même faille.
            'lignes.*.produit_id' => ['required', 'integer', new ExisteDansEntreprise('produits')],
            'lignes.*.variante_id' => ['nullable', 'integer', new ExisteDansEntreprise('variantes_produits')],
            'lignes.*.designation' => 'required|string',
            'lignes.*.quantite' => 'required|numeric|min:1',
            'lignes.*.prix_unitaire' => 'required|numeric|min:0',
            'lignes.*.remise_type' => 'nullable|string',
            'lignes.*.remise_valeur' => 'nullable|numeric',
        ]);

        $validated['entreprise_id'] = $request->user()->entreprise_id;
        $validated['user_id'] = $request->user()->id;

        // Rejeu d'un item de synchronisation : le devis existe déjà.
        if ($existant = $this->trouverParIdLocal(Devis::class, $validated['id_local'] ?? null, ['entreprise_id' => $validated['entreprise_id']])) {
            return response()->json([
                'message' => 'Devis déjà créé (rejeu de synchronisation).',
                'idempotent' => true,
                'data' => $existant->load('lignes'),
            ]);
        }

        // Le numéro est attribué par le serveur. Un numéro fourni par le client
        // contournait le compteur et n'était unique que globalement (donc un
        // devis d'une entreprise bloquait le numéro d'une autre).
        $devis = DB::transaction(function () use ($request, $validated) {
            $devis = Devis::create(array_merge($validated, [
                'numero' => $this->numerotation->suivant($request->user()->entreprise_id, 'devis'),
            ]));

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

            return $devis;
        });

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
        return response()->json([
            'data' => $this->numerotation->apercu($request->user()->entreprise_id, 'devis'),
        ]);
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
            // Numéro de facture réservé sur le compteur verrouillé
            $numero = $this->numerotation->suivant($request->user()->entreprise_id, 'facture');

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
