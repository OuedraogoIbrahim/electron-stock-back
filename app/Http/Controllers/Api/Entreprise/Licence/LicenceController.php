<?php

namespace App\Http\Controllers\Api\Entreprise\Licence;

use App\Http\Controllers\Controller;
use App\Models\Licence;
use App\Services\LicenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Consultation et vérification de la licence de l'entreprise connectée.
 */
class LicenceController extends Controller
{
    public function __construct(private readonly LicenceService $licences)
    {
    }

    /**
     * GET /entreprise/licence
     * État courant de la licence, sans enregistrer de vérification.
     */
    public function show(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $licence = $this->licences->trouver($entrepriseId);

        return response()->json([
            'data' => [
                'licence' => $licence?->toApiArray() ?? [
                    'entreprise_id' => $entrepriseId,
                    'statut' => 'absente',
                    'valide' => false,
                    'jours_restants' => 0,
                ],
                'server_time' => now()->toIso8601String(),
                'verification_max_heures' => (int) config('licence.verification_max_heures', 48),
                'avertissement_jours' => (int) config('licence.avertissement_jours', 7),
            ],
        ]);
    }

    /**
     * POST /entreprise/licence/verifier
     * Vérification obligatoire (au moins toutes les 48 h): enregistre l'heure
     * serveur et le poste, puis retourne un jeton signé pour le cache local.
     */
    public function verifier(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'machine_id' => 'nullable|string|max:128',
            'nom_machine' => 'nullable|string|max:255',
            'version_app' => 'nullable|string|max:50',
        ]);

        $donnees = $this->licences->verifier(
            $request->user()->entreprise_id,
            $validated['machine_id'] ?? null,
            $validated['nom_machine'] ?? null,
            $validated['version_app'] ?? null,
        );

        return response()->json(['data' => $donnees]);
    }
}
