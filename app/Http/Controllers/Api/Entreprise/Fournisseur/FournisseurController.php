<?php

namespace App\Http\Controllers\Api\Entreprise\Fournisseur;

use App\Http\Controllers\Controller;
use App\Models\Fournisseur;
use App\Models\ReceptionFournisseur;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class FournisseurController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    public function index(Request $request): JsonResponse
    {
        $query = Fournisseur::where('entreprise_id', $request->user()->entreprise_id)
            ->orderBy('nom');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_local'  => 'nullable|string|max:64',
            'nom'       => 'required|string|max:150',
            'telephone' => 'nullable|string|max:30',
            'email'     => 'nullable|email|max:150',
            'adresse'   => 'nullable|string|max:255',
            'actif'     => 'sometimes|boolean',
        ]);

        $validated['entreprise_id'] = $request->user()->entreprise_id;

        [$fournisseur, $rejeu] = $this->creerIdempotent(
            Fournisseur::class,
            $validated['id_local'] ?? null,
            ['entreprise_id' => $validated['entreprise_id']],
            fn () => Fournisseur::create($validated),
        );

        if ($rejeu) {
            return response()->json([
                'message'    => 'Fournisseur déjà créé (rejeu de synchronisation).',
                'idempotent' => true,
                'data'       => $fournisseur,
            ]);
        }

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
            ->selectRaw('COALESCE(SUM('.ReceptionFournisseur::SOLDE_RESTANT_SQL.'), 0) as dette')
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
