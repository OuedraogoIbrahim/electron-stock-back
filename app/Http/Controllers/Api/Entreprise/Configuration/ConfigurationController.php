<?php

namespace App\Http\Controllers\Api\Entreprise\Configuration;

use App\Http\Controllers\Controller;
use App\Traits\Auditable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConfigurationController extends Controller
{
    use Auditable;

    /**
     * GET /entreprise/configuration
     * Retourne la configuration de l'entreprise connectée.
     */
    public function index(Request $request): JsonResponse
    {
        $configuration = $request->user()
            ->entreprise
            ->configuration;

        return response()->json([
            'data' => $configuration,
        ]);
    }

    /**
     * PUT /entreprise/configuration
     * Met à jour la configuration (permission : configuration.manage).
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mode_authentification_hors_ligne'    => 'sometimes|in:souple,stricte',
            'duree_tolerance_token_expire_heures' => 'sometimes|integer|min:1',
            'devise_defaut'                        => 'sometimes|string|max:10',
            'format_date'                          => 'sometimes|string|max:20',
            'seuil_alerte_stock_defaut'            => 'sometimes|integer|min:0',
            'methode_valorisation_stock'           => 'sometimes|in:FIFO,LIFO,CMP',
            'autoriser_stock_negatif'              => 'sometimes|boolean',
            'sessions_caisse_obligatoires'         => 'sometimes|boolean',
            'prefixe_numero_vente'                 => 'sometimes|string|max:20',
            'gestion_clients_activee'              => 'sometimes|boolean',
            'tva_activee'                          => 'sometimes|boolean',
            'taux_tva_defaut'                      => 'sometimes|numeric|min:0|max:100',
        ]);

        $configuration = $request->user()
            ->entreprise
            ->configuration;

        $avant = $configuration->toArray();

        $configuration->update($validated);

        static::logSuccess(
            action: 'update',
            entiteType: 'Configuration',
            entiteId: $configuration->id,
            avant: $avant,
            apres: $configuration->fresh()->toArray(),
        );

        return response()->json([
            'message' => 'Configuration mise à jour.',
            'data'    => $configuration->fresh(),
        ]);
    }
}
