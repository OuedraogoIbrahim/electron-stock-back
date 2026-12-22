<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Services\PlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Configuration des plans (tarifs, limites et durée d'essai) par le
 * superadministrateur.
 */
class PlanAdminController extends Controller
{
    public function __construct(private readonly PlanService $plans)
    {
    }

    /**
     * GET /superadmin/plans
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => [
                'plans' => $this->plans->plansPublics(),
                'essai_jours' => $this->plans->essaiJours(),
            ],
        ]);
    }

    /**
     * PUT /superadmin/plans/{plan}
     */
    public function update(Request $request, string $plan): JsonResponse
    {
        $plansValides = array_keys((array) config('plans.plans', []));

        if (! in_array($plan, $plansValides, true)) {
            return response()->json(['message' => 'Plan inconnu.'], 404);
        }

        $estPayant = in_array($plan, ['pro', 'business'], true);
        $reglePrix = $estPayant
            ? ['sometimes', 'required', 'integer', 'min:1', 'max:1000000000']
            : ['prohibited'];

        $validated = $request->validate([
            'prix_1_mois' => $reglePrix,
            'prix_6_mois' => $reglePrix,
            'prix_12_mois' => $reglePrix,
            'entrepots' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'utilisateurs' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'messages_ia_mois' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000000'],
            'essai_jours' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            'plan' => ['prohibited'],
        ], [
            'entrepots.min' => 'Le nombre d’entrepôts doit être au moins 1 (ou illimité).',
            'utilisateurs.min' => 'Le nombre d’utilisateurs doit être au moins 1 (ou illimité).',
            'essai_jours.min' => 'La durée de l’essai doit être au moins 1 jour.',
        ]);

        $miseAJour = $this->plans->mettreAJourPlan($plan, $validated);

        return response()->json([
            'message' => 'Paramètres du plan mis à jour.',
            'data' => $miseAJour,
        ]);
    }
}
