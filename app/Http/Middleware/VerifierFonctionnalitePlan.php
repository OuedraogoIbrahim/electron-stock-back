<?php

namespace App\Http\Middleware;

use App\Services\PlanService;
use Closure;
use Illuminate\Http\Request;

/**
 * Réserve une fonctionnalité aux plans qui l'incluent. Le contrôle est
 * indépendant du rôle administrateur : le plan de l'entreprise prime.
 */
class VerifierFonctionnalitePlan
{
    public function __construct(private readonly PlanService $plans)
    {
    }

    public function handle(Request $request, Closure $next, string $fonctionnalite): mixed
    {
        $user = $request->user();

        if (! $user?->entreprise_id) {
            return response()->json([
                'message' => "Aucune entreprise n'est associée à ce compte.",
                'error' => 'LICENCE_ABSENTE',
            ], 403);
        }

        $entrepriseId = (int) $user->entreprise_id;

        if ($this->plans->aFonctionnalite($entrepriseId, $fonctionnalite)) {
            return $next($request);
        }

        $libelles = [
            'tresorerie' => 'Trésorerie',
            'comptabilite' => 'Comptabilité et états financiers',
            'inventaire_physique' => 'Inventaire physique',
            'ia' => 'Assistant IA',
        ];

        $plansRequis = [
            'tresorerie' => 'pro',
        ];
        $planRequis = $plansRequis[$fonctionnalite] ?? 'business';

        return response()->json([
            'message' => sprintf(
                'La fonctionnalité « %s » est réservée au plan %s.',
                $libelles[$fonctionnalite] ?? $fonctionnalite,
                $this->plans->libelle($planRequis),
            ),
            'error' => 'PLAN_FEATURE_LOCKED',
            'fonctionnalite' => $fonctionnalite,
            'plan_actuel' => $this->plans->planPourEntreprise($entrepriseId),
            'plan_requis' => $planRequis,
        ], 403);
    }
}
