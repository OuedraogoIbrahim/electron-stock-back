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
use Illuminate\Support\Facades\DB;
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

        $sessions = $query->paginate(20);
        $sessions->getCollection()->transform(fn (SessionCaisse $session) => $this->presenter($session));

        return response()->json(['data' => $sessions]);
    }

    public function active(Request $request): JsonResponse
    {
        $request->validate(['entrepot_id' => 'required|integer']);

        $session = SessionCaisse::where('entreprise_id', $request->user()->entreprise_id)
            ->where('entrepot_id', $request->integer('entrepot_id'))
            ->where('statut', 'ouverte')
            ->with(['entrepot:id,nom', 'user:id,nom,prenom'])
            ->first();

        return response()->json(['data' => $session ? $this->presenter($session) : null]);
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
                'data'       => $this->presenter($existante),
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
            'data'    => $this->presenter($session->load(['entrepot:id,nom', 'user:id,nom,prenom'])),
        ], 201);
    }

    public function fermer(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'montant_final_compte' => 'required|numeric|min:0',
        ]);

        $resultat = DB::transaction(function () use ($request, $id, $validated) {
            $session = SessionCaisse::where('entreprise_id', $request->user()->entreprise_id)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($session->statut !== 'ouverte') {
                throw ValidationException::withMessages([
                    'statut' => ['Cette session est déjà fermée.'],
                ]);
            }

            $ventilation = $this->ventilation($session);
            $montantTheorique = round((float) $session->montant_initial + $ventilation['especes'], 2);
            $montantCompte = round((float) $validated['montant_final_compte'], 2);
            $ecart = round($montantCompte - $montantTheorique, 2);

            $avant = $session->toArray();
            $session->update([
                'statut'                  => 'fermee',
                'montant_especes'         => $ventilation['especes'],
                'montant_mobile_money'    => $ventilation['mobile_money'],
                'montant_carte'           => $ventilation['carte'],
                'montant_virement'        => $ventilation['virement'],
                'montant_credit'          => $ventilation['credit'],
                'montant_final_theorique' => $montantTheorique,
                'montant_final_compte'    => $montantCompte,
                'ecart'                   => $ecart,
                'date_fermeture'          => now(),
            ]);

            return [
                'session' => $session->fresh(['entrepot:id,nom', 'user:id,nom,prenom']),
                'avant'   => $avant,
            ];
        });

        $session = $resultat['session'];
        static::logSuccess('update', 'SessionCaisse', $session->id, $resultat['avant'], $session->toArray());

        return response()->json([
            'message' => 'Session de caisse fermée.',
            'data'    => $this->presenter($session),
        ]);
    }

    /**
     * Somme des paiements par mode pour les ventes valides rattachées à la session.
     *
     * @return array{especes: float, mobile_money: float, carte: float, virement: float, credit: float}
     */
    private function ventilation(SessionCaisse $session): array
    {
        $totaux = PaiementVente::query()
            ->join('ventes', 'ventes.id', '=', 'paiements_vente.vente_id')
            ->where('ventes.entreprise_id', $session->entreprise_id)
            ->where('ventes.session_caisse_id', $session->id)
            ->where('ventes.type', 'vente')
            ->where('ventes.statut', '!=', 'annulee')
            ->selectRaw('paiements_vente.mode_paiement as mode, COALESCE(SUM(paiements_vente.montant), 0) as total')
            ->groupBy('paiements_vente.mode_paiement')
            ->pluck('total', 'mode');

        $ventilation = [
            'especes'      => 0.0,
            'mobile_money' => 0.0,
            'carte'        => 0.0,
            'virement'     => 0.0,
            'credit'       => 0.0,
        ];

        foreach (array_keys($ventilation) as $mode) {
            $ventilation[$mode] = round((float) ($totaux[$mode] ?? 0), 2);
        }

        return $ventilation;
    }

    /**
     * Une session fermée conserve la ventilation figée à sa clôture. Les sessions
     * ouvertes et les anciennes sessions sans snapshot sont calculées en direct.
     *
     * @return array{especes: float, mobile_money: float, carte: float, virement: float, credit: float}
     */
    private function ventilationSnapshot(SessionCaisse $session): array
    {
        $snapshot = [
            'especes'      => $session->montant_especes,
            'mobile_money' => $session->montant_mobile_money,
            'carte'        => $session->montant_carte,
            'virement'     => $session->montant_virement,
            'credit'       => $session->montant_credit,
        ];

        foreach ($snapshot as $valeur) {
            if ($valeur === null) {
                return $this->ventilation($session);
            }
        }

        return array_map(fn ($valeur) => round((float) $valeur, 2), $snapshot);
    }

    /** @return array<string, mixed> */
    private function presenter(SessionCaisse $session): array
    {
        $ventilation = $this->ventilationSnapshot($session);
        $data = $session->toArray();
        $data['montant_especes']      = $ventilation['especes'];
        $data['montant_mobile_money'] = $ventilation['mobile_money'];
        $data['montant_carte']        = $ventilation['carte'];
        $data['montant_virement']     = $ventilation['virement'];
        $data['montant_credit']       = $ventilation['credit'];
        $data['total_encaisse']       = round(
            $ventilation['especes'] + $ventilation['mobile_money'] + $ventilation['carte'] + $ventilation['virement'],
            2
        );

        return $data;
    }
}
