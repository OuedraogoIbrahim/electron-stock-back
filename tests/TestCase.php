<?php

namespace Tests;

use App\Models\Licence;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Crée (ou réutilise) une licence active pour une entreprise de test.
     */
    protected function activerLicence(
        int $entrepriseId,
        ?CarbonInterface $expiration = null,
        string $plan = 'business',
    ): Licence
    {
        return Licence::firstOrCreate(
            ['entreprise_id' => $entrepriseId],
            [
                'reference' => sprintf('LIC-TEST-%05d', $entrepriseId),
                'plan' => $plan,
                'date_debut' => now()->subDay(),
                'date_expiration' => $expiration ?? now()->addYear(),
                'statut' => Licence::STATUT_ACTIVE,
            ],
        );
    }
}
