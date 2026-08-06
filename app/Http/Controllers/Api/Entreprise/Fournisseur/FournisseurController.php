<?php

namespace App\Http\Controllers\Api\Entreprise\Fournisseur;

use App\Http\Controllers\Controller;
use App\Models\Fournisseur;
use App\Models\ReceptionFournisseur;
use App\Traits\Auditable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class FournisseurController extends Controller
{
    use Auditable;

    public function index(Request $request): JsonResponse
    {
        $fournisseurs = Fournisseur::where('entreprise_id', $request->user()->entreprise_id)
            ->orderBy('nom')
            ->get();

        Log::info($fournisseurs);

        return response()->json(['data' => $fournisseurs]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nom'       => 'required|string|max:150',
            'telephone' => 'nullable|string|max:30',
            'email'     => 'nullable|email|max:150',
            'adresse'   => 'nullable|string|max:255',
            'actif'     => 'sometimes|boolean',
        ]);

        $validated['entreprise_id'] = $request->user()->entreprise_id;
        $fournisseur = Fournisseur::create($validated);

        static::logSuccess('create', 'Fournisseur', $fournisseur->id, null, $fournisseur->toArray());

        return response()->json([
            'message' => 'Fournisseur créé.',
            'data'    => $fournisseur,
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $fournisseur = Fournisseur::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        $detteTotale = (float) ReceptionFournisseur::where('fournisseur_id', $fournisseur->id)
            ->whereIn('statut_paiement', ['impayee', 'partielle'])
            ->selectRaw('COALESCE(SUM(montant_total - montant_paye), 0) as dette')
            ->value('dette');

        $receptions = ReceptionFournisseur::where('fournisseur_id', $fournisseur->id)
            ->latest('created_at')
            ->get();

        return response()->json([
            'data' => array_merge($fournisseur->toArray(), [
                'dette_totale' => $detteTotale,
                'receptions'   => $receptions,
            ]),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $fournisseur = Fournisseur::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        $validated = $request->validate([
            'nom'       => 'sometimes|string|max:150',
            'telephone' => 'sometimes|nullable|string|max:30',
            'email'     => 'sometimes|nullable|email|max:150',
            'adresse'   => 'sometimes|nullable|string|max:255',
            'actif'     => 'sometimes|boolean',
        ]);

        $avant = $fournisseur->toArray();
        $fournisseur->update($validated);

        static::logSuccess('update', 'Fournisseur', $fournisseur->id, $avant, $fournisseur->fresh()->toArray());

        return response()->json([
            'message' => 'Fournisseur mis à jour.',
            'data'    => $fournisseur->fresh(),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $fournisseur = Fournisseur::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        $avant = $fournisseur->toArray();
        $nouveauStatut = !$fournisseur->actif;
        $fournisseur->update(['actif' => $nouveauStatut]);

        $message = $nouveauStatut ? 'Fournisseur activé.' : 'Fournisseur désactivé.';

        static::logSuccess('delete', 'Fournisseur', $fournisseur->id, $avant, $fournisseur->fresh()->toArray());

        return response()->json(['message' => $message]);
    }
}
