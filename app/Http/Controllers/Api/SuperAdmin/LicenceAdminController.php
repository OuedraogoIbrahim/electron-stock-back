<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Entreprise;
use App\Models\Licence;
use App\Services\LicenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Gestion des licences par le superadmin : liste des entreprises, création /
 * renouvellement d'une licence avec date d'expiration, révocation.
 */
class LicenceAdminController extends Controller
{
    public function __construct(private readonly LicenceService $licences)
    {
    }

    /**
     * GET /superadmin/entreprises
     * Liste toutes les entreprises avec leur licence et leurs compteurs.
     */
    public function entreprises(Request $request): JsonResponse
    {
        $recherche = trim((string) $request->query('recherche', ''));

        $entreprises = Entreprise::query()
            ->withCount('users')
            ->when($recherche !== '', function ($query) use ($recherche) {
                $query->where(function ($q) use ($recherche) {
                    $q->where('nom', 'like', "%{$recherche}%")
                        ->orWhere('email', 'like', "%{$recherche}%")
                        ->orWhere('telephone', 'like', "%{$recherche}%");
                });
            })
            ->orderBy('nom')
            ->get()
            ->map(function (Entreprise $entreprise) {
                $licence = $this->licences->trouver($entreprise->id);

                return [
                    'id' => $entreprise->id,
                    'nom' => $entreprise->nom,
                    'email' => $entreprise->email,
                    'telephone' => $entreprise->telephone,
                    'actif' => (bool) $entreprise->actif,
                    'users_count' => $entreprise->users_count,
                    'creee_le' => $entreprise->created_at?->toIso8601String(),
                    'licence' => $licence?->toApiArray(),
                    'licence_statut' => $licence?->statutEffectif() ?? 'absente',
                ];
            });

        $stats = [
            'total' => $entreprises->count(),
            'actives' => $entreprises->where('licence_statut', 'active')->count(),
            'expirees' => $entreprises->where('licence_statut', 'expiree')->count(),
            'revoquees' => $entreprises->where('licence_statut', 'revoquee')->count(),
            'absentes' => $entreprises->where('licence_statut', 'absente')->count(),
        ];

        return response()->json([
            'data' => $entreprises->values(),
            'stats' => $stats,
        ]);
    }

    /**
     * POST /superadmin/entreprises/{entreprise}/licence
     * Crée ou renouvelle la licence avec la date d'expiration choisie.
     */
    public function definir(Request $request, Entreprise $entreprise): JsonResponse
    {
        $validated = $request->validate([
            'date_expiration' => 'required|date|after:now',
            'plan' => ['nullable', 'string', Rule::in(['pro', 'business'])],
        ], [
            'date_expiration.after' => "La date d'expiration doit être dans le futur.",
            'plan.in' => "La formule doit être « pro » ou « business ».",
        ]);

        $licence = $this->licences->definir(
            $entreprise,
            Carbon::parse($validated['date_expiration']),
            $validated['plan'] ?? null,
        );

        return response()->json([
            'message' => 'Licence enregistrée.',
            'data' => $licence->toApiArray(),
        ]);
    }

    /**
     * DELETE /superadmin/entreprises/{entreprise}/licence
     * Révoque la licence de l'entreprise.
     */
    public function revoquer(Request $request, Entreprise $entreprise): JsonResponse
    {
        $validated = $request->validate([
            'motif' => 'nullable|string|max:500',
        ]);

        $licence = $this->licences->trouver($entreprise->id);
        if (! $licence) {
            return response()->json(['message' => 'Aucune licence à révoquer.'], 404);
        }

        $licence = $this->licences->revoquer($licence, $validated['motif'] ?? null);

        return response()->json([
            'message' => 'Licence révoquée.',
            'data' => $licence->toApiArray(),
        ]);
    }

    /**
     * GET /superadmin/entreprises/{entreprise}/licence
     * Détail complet d'une licence + postes activés.
     */
    public function show(Entreprise $entreprise): JsonResponse
    {
        $licence = $this->licences->trouver($entreprise->id);

        return response()->json([
            'data' => [
                'entreprise' => $entreprise->only(['id', 'nom', 'email', 'telephone', 'actif']),
                'licence' => $licence?->toApiArray(),
                'activations' => $licence
                    ? $licence->activations()->orderByDesc('derniere_connexion_at')->get()
                    : [],
            ],
        ]);
    }
}
