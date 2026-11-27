<?php

namespace App\Http\Controllers\Api\Entreprise\Caisse;

use App\Http\Controllers\Controller;
use App\Models\PaiementVente;
use App\Models\SessionCaisse;
use App\Models\Vente;
use App\Rules\ExisteDansEntreprise;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SessionCaisseController extends Controller
{
    use Auditable;
    use HandlesIdempotency;

    public function index(Request $request): JsonResponse
    {
        $query = SessionCaisse::where('entreprise_id', $request->user()->entreprise_id)
            ->with(['entrepot:id,nom', 'user:id,nom,prenom'])
            ->orderByDesc('date_ouverture');

        if ($request->filled('statut')) {
            $query->where('statut', $request->string('statut'));
        }
        if ($request->filled('entrepot_id')) {
            $query->where('entrepot_id', $request->integer('entrepot_id'));
        }
        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        return response()->json(['data' => $query->paginate(20)]);
    }

    public function active(Request $request): JsonResponse
    {
        $request->validate(['entrepot_id' => 'required|integer']);

        $session = SessionCaisse::where('entreprise_id', $request->user()->entreprise_id)
            ->where('entrepot_id', $request->integer('entrepot_id'))
            ->where('statut', 'ouverte')
            ->with(['entrepot:id,nom', 'user:id,nom,prenom'])
            ->first();

        return response()->json(['data' => $session]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_local'        => 'nullable|string|max:64',
            'entrepot_id'     => ['required', 'integer', new ExisteDansEntreprise('entrepots')],
            'montant_initial' => 'required|numeric|min:0',
        ]);

        $entrepriseId = $request->user()->entreprise_id;

        // Rejeu d'un item de synchronisation : la session a déjà été ouverte.
        // Vérifié avant le garde-fou « session déjà ouverte », qui sinon
        // renverrait une erreur de validation sur un simple rejeu.
        if ($existante = $this->trouverParIdLocal(SessionCaisse::class, $validated['id_local'] ?? null, ['entreprise_id' => $entrepriseId])) {
            return response()->json([
                'message'    => 'Session déjà ouverte (rejeu de synchronisation).',
                'idempotent' => true,
                'data'       => $existante,
            ]);
        }

        $existe = SessionCaisse::where('entreprise_id', $entrepriseId)
            ->where('entrepot_id', $validated['entrepot_id'])
            ->where('statut', 'ouverte')
            ->exists();

        if ($existe) {
            throw ValidationException::withMessages([
                'entrepot_id' => ['Une session est déjà ouverte pour cet entrepôt.'],
            ]);
        }

        $session = SessionCaisse::create([
            'entreprise_id'   => $entrepriseId,
            'id_local'        => $validated['id_local'] ?? null,
            'entrepot_id'     => $validated['entrepot_id'],
            'user_id'         => $request->user()->id,
            'statut'          => 'ouverte',
            'montant_initial' => $validated['montant_initial'],
            'date_ouverture'  => now(),
        ]);

        static::logSuccess('create', 'SessionCaisse', $session->id, null, $session->toArray());

        return response()->json([
            'message' => 'Session de caisse ouverte.',
            'data'    => $session->load(['entrepot:id,nom', 'user:id,nom,prenom']),
        ], 201);
    }

    public function fermer(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'montant_final_compte' => 'required|numeric|min:0',
        ]);

        $session = SessionCaisse::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        if ($session->statut !== 'ouverte') {
            throw ValidationException::withMessages([
                'statut' => ['Cette session est déjà fermée.'],
            ]);
        }

        $especesEncaissees = (float) PaiementVente::whereIn('vente_id', function ($q) use ($session) {
            $q->select('id')
                ->from('ventes')
                ->where('session_caisse_id', $session->id);
        })
            ->where('mode_paiement', 'especes')
            ->sum('montant');

        $montantTheorique = (float) $session->montant_initial + $especesEncaissees;
        $montantCompte = (float) $validated['montant_final_compte'];
        $ecart = $montantCompte - $montantTheorique;

        $avant = $session->toArray();
        $session->update([
            'statut'                  => 'fermee',
            'montant_final_theorique' => $montantTheorique,
            'montant_final_compte'    => $montantCompte,
            'ecart'                   => $ecart,
            'date_fermeture'          => now(),
        ]);

        static::logSuccess('update', 'SessionCaisse', $session->id, $avant, $session->fresh()->toArray());

        return response()->json([
            'message' => 'Session de caisse fermée.',
            'data'    => $session->fresh(['entrepot:id,nom', 'user:id,nom,prenom']),
        ]);
    }
}
