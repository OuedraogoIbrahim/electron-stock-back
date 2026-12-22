<?php

namespace App\Http\Controllers\Api\Entreprise\Licence;

use App\Http\Controllers\Controller;
use App\Services\PlanService;
use Illuminate\Http\JsonResponse;

/**
 * Expose les tarifs, limites et fonctionnalités des plans aux entreprises
 * connectées, afin que le frontend ne duplique plus ces valeurs.
 */
class PlanController extends Controller
{
    public function __construct(private readonly PlanService $plans)
    {
    }

    /**
     * GET /entreprise/plans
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
     * GET /entreprise/plans-publics
     * Informations minimales affichables avant l'inscription.
     */
    public function publics(): JsonResponse
    {
        return response()->json([
            'data' => [
                'essai_jours' => $this->plans->essaiJours(),
                'plans' => [
                    'pro' => ['prix' => $this->plans->prix('pro')],
                    'business' => ['prix' => $this->plans->prix('business')],
                ],
            ],
        ]);
    }
}
