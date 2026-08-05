<?php

namespace App\Http\Controllers\Api\Entreprise\Client;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Vente;
use App\Traits\Auditable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    use Auditable;

    public function index(Request $request): JsonResponse
    {
        $clients = Client::where('entreprise_id', $request->user()->entreprise_id)
            ->where('actif', true)
            ->orderBy('nom')
            ->get();

        return response()->json(['data' => $clients]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nom'           => 'required|string|max:150',
            'telephone'     => 'nullable|string|max:30',
            'email'         => 'nullable|email|max:150',
            'adresse'       => 'nullable|string|max:255',
            'limite_credit' => 'nullable|numeric|min:0',
            'actif'         => 'sometimes|boolean',
        ]);

        $validated['entreprise_id'] = $request->user()->entreprise_id;
        $client = Client::create($validated);

        static::logSuccess('create', 'Client', $client->id, null, $client->toArray());

        return response()->json([
            'message' => 'Client créé.',
            'data'    => $client,
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $client = Client::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        $creanceActuelle = (float) Vente::where('client_id', $client->id)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereIn('statut_paiement', ['impayee', 'partielle'])
            ->selectRaw('COALESCE(SUM(total - montant_paye), 0) as creance')
            ->value('creance');

        return response()->json([
            'data' => array_merge($client->toArray(), [
                'creance_actuelle' => $creanceActuelle,
            ]),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $client = Client::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        $validated = $request->validate([
            'nom'           => 'sometimes|string|max:150',
            'telephone'     => 'sometimes|nullable|string|max:30',
            'email'         => 'sometimes|nullable|email|max:150',
            'adresse'       => 'sometimes|nullable|string|max:255',
            'limite_credit' => 'sometimes|nullable|numeric|min:0',
            'actif'         => 'sometimes|boolean',
        ]);

        $avant = $client->toArray();
        $client->update($validated);

        static::logSuccess('update', 'Client', $client->id, $avant, $client->fresh()->toArray());

        return response()->json([
            'message' => 'Client mis à jour.',
            'data'    => $client->fresh(),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $client = Client::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        $avant = $client->toArray();
        $client->update(['actif' => false]);

        static::logSuccess('delete', 'Client', $client->id, $avant, $client->fresh()->toArray());

        return response()->json(['message' => 'Client désactivé.']);
    }
}
