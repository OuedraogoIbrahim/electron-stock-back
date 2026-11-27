<?php

namespace App\Http\Controllers\Api\Entreprise\Client;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Vente;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    public function index(Request $request): JsonResponse
    {
        $query = Client::where('entreprise_id', $request->user()->entreprise_id)
            ->where('actif', true)
            ->orderBy('nom');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_local'      => 'nullable|string|max:64',
            'nom'           => 'required|string|max:150',
            'telephone'     => 'nullable|string|max:30',
            'email'         => 'nullable|email|max:150',
            'adresse'       => 'nullable|string|max:255',
            'limite_credit' => 'nullable|numeric|min:0',
            'actif'         => 'sometimes|boolean',
        ]);

        $validated['entreprise_id'] = $request->user()->entreprise_id;

        [$client, $rejeu] = $this->creerIdempotent(
            Client::class,
            $validated['id_local'] ?? null,
            ['entreprise_id' => $validated['entreprise_id']],
            fn () => Client::create($validated),
        );

        if ($rejeu) {
            return response()->json([
                'message'    => 'Client déjà créé (rejeu de synchronisation).',
                'idempotent' => true,
                'data'       => $client,
            ]);
        }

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
