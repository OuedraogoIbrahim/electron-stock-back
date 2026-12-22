<?php

namespace App\Http\Controllers\Api\Entreprise;

use App\Http\Controllers\Controller;
use App\Traits\Auditable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class EntrepriseController extends Controller
{
    use Auditable;

    /**
     * GET /entreprise/infos
     * Retourne les informations de l'entreprise connectée.
     */
    public function index(Request $request): JsonResponse
    {
        $entreprise = $request->user()->entreprise;
        if($entreprise->logo){
            $entreprise->logo = env("APP_URL")."/storage/".$entreprise->logo;
        }

        return response()->json([
            'data' => $entreprise,
        ]);
    }

    /**
     * PUT /entreprise/infos
     * Met à jour les informations textuelles de l'entreprise (sans logo).
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nom' => 'sometimes|string|max:255',
            'adresse' => 'sometimes|nullable|string|max:500',
            'telephone' => 'sometimes|nullable|string|max:50',
            'email' => 'sometimes|nullable|email|max:255',
            // Informations légales
            'ifu' => 'sometimes|nullable|string|max:50',
            'rccm' => 'sometimes|nullable|string|max:100',
            'regime_fiscal' => 'sometimes|nullable|string|max:100',
            // Coordonnées de paiement
            'mobile_money' => 'sometimes|nullable|string|max:50',
            'nom_banque' => 'sometimes|nullable|string|max:255',
            'iban' => 'sometimes|nullable|string|max:50',
            'rib' => 'sometimes|nullable|string|max:50',
        ]);

        $entreprise = $request->user()->entreprise;
        $avant = $entreprise->toArray();

        $entreprise->update($validated);

        static::logSuccess(
            action: 'update',
            entiteType: 'Entreprise',
            entiteId: $entreprise->id,
            avant: $avant,
            apres: $entreprise->fresh()->toArray(),
        );

        return response()->json([
            'message' => 'Informations de l\'entreprise mises à jour.',
            'data' => $entreprise->fresh(),
        ]);
    }

    /**
     * POST /entreprise/logo
     * Met à jour uniquement le logo de l'entreprise.
     */
    public function updateLogo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'logo' => 'required|image|mimes:jpeg,png,jpg,gif|max:2048',
        ]);

        $entreprise = $request->user()->entreprise;
        $avant = $entreprise->toArray();

        // Supprimer l'ancien logo s'il existe
        if ($entreprise->logo) {
            Storage::disk('public')->delete($entreprise->logo);
        }

        // Stocker le nouveau logo
        $logoPath = $request->file('logo')->store('logos', 'public');
        $entreprise->update(['logo' => $logoPath]);

        static::logSuccess(
            action: 'update_logo',
            entiteType: 'Entreprise',
            entiteId: $entreprise->id,
            avant: ['logo' => $avant['logo']],
            apres: ['logo' => $logoPath],
        );

        return response()->json([
            'message' => 'Logo mis à jour avec succès.',
            'data' => $entreprise->fresh(),
        ]);
    }

    /**
     * DELETE /entreprise/logo
     * Supprime le logo de l'entreprise.
     */
    public function deleteLogo(Request $request): JsonResponse
    {
        $entreprise = $request->user()->entreprise;

        if ($entreprise->logo) {
            Storage::disk('public')->delete($entreprise->logo);
            $entreprise->update(['logo' => null]);

            static::logSuccess(
                action: 'delete_logo',
                entiteType: 'Entreprise',
                entiteId: $entreprise->id,
                avant: ['logo' => $entreprise->logo],
                apres: ['logo' => null],
            );
        }

        return response()->json([
            'message' => 'Logo supprimé avec succès.',
            'data' => $entreprise->fresh(),
        ]);
    }
}
