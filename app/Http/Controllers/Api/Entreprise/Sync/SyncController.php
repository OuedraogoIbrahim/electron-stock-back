<?php

namespace App\Http\Controllers\Api\Entreprise\Sync;

use App\Http\Controllers\Controller;
use App\Models\Configuration;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Entrepot;
use App\Models\CategorieProduit;
use App\Models\Produit;
use App\Models\MouvementStock;
use App\Models\Stock;
use App\Models\VarianteProduit;
use App\Models\Client;
use App\Models\SessionCaisse;
use App\Models\Vente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SyncController extends Controller
{
    /**
     * GET /entreprise/sync-status
     * Renvoie le statut de synchronisation des données de l'entreprise.
     */
    public function status(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;

        // 1. Configuration
        $configQuery = Configuration::where('entreprise_id', $entrepriseId);
        $configUpdatedAt = $configQuery->max('updated_at');

        // 2. Roles (rôles système + rôles personnalisés de l'entreprise)
        $rolesQuery = Role::where(function ($query) use ($entrepriseId) {
            $query->where('est_systeme', true)
                  ->orWhere('entreprise_id', $entrepriseId);
        });
        $rolesUpdatedAt = $rolesQuery->max('updated_at');
        $rolesCount = $rolesQuery->count();

        // 3. Permissions (toutes les permissions globales)
        $permissionsUpdatedAt = Permission::max('updated_at');
        $permissionsCount = Permission::count();

        // 4. Users (de l'entreprise)
        $usersQuery = User::where('entreprise_id', $entrepriseId);
        $usersUpdatedAt = $usersQuery->max('updated_at');
        $usersCount = $usersQuery->count();

        // 5. Entrepôts
        $entrepotsQuery = Entrepot::where('entreprise_id', $entrepriseId);
        $entrepotsUpdatedAt = $entrepotsQuery->max('updated_at');
        $entrepotsCount = $entrepotsQuery->count();

        // 6. Catégories produits
        $categoriesQuery = CategorieProduit::where('entreprise_id', $entrepriseId);
        $categoriesUpdatedAt = $categoriesQuery->max('updated_at');
        $categoriesCount = $categoriesQuery->count();

        // 7. Produits
        $produitsQuery = Produit::where('entreprise_id', $entrepriseId);
        $produitsUpdatedAt = $produitsQuery->max('updated_at');
        $produitsCount = $produitsQuery->count();

        // 8. Stocks
        $stocksQuery = Stock::whereHas('produit', function ($q) use ($entrepriseId) {
            $q->where('entreprise_id', $entrepriseId);
        });
        $stocksUpdatedAt = $stocksQuery->max('updated_at');
        $stocksCount = $stocksQuery->count();

        // 9. Mouvements de stock (created_at uniquement — modèle immuable)
        $mouvementsQuery = MouvementStock::where('entreprise_id', $entrepriseId);
        $mouvementsUpdatedAt = $mouvementsQuery->max('created_at');
        $mouvementsCount = $mouvementsQuery->count();

        // 9. Variantes produits
        $variantesQuery = VarianteProduit::whereHas('produit', function ($q) use ($entrepriseId) {
            $q->where('entreprise_id', $entrepriseId);
        });
        $variantesUpdatedAt = $variantesQuery->max('updated_at');
        $variantesCount = $variantesQuery->count();

        // 10. Clients
        $clientsQuery = Client::where('entreprise_id', $entrepriseId);
        $clientsUpdatedAt = $clientsQuery->max('updated_at');
        $clientsCount = $clientsQuery->count();

        // 11. Sessions caisse
        $sessionsQuery = SessionCaisse::where('entreprise_id', $entrepriseId);
        $sessionsUpdatedAt = $sessionsQuery->max('updated_at');
        $sessionsCount = $sessionsQuery->count();

        // 12. Ventes (created_at — immuable)
        $ventesQuery = Vente::where('entreprise_id', $entrepriseId);
        $ventesUpdatedAt = $ventesQuery->max('created_at');
        $ventesCount = $ventesQuery->count();

        return response()->json([
            'data' => [
                'configuration' => [
                    'updated_at' => $configUpdatedAt ? \Carbon\Carbon::parse($configUpdatedAt)->toIso8601String() : null,
                ],
                'roles' => [
                    'updated_at' => $rolesUpdatedAt ? \Carbon\Carbon::parse($rolesUpdatedAt)->toIso8601String() : null,
                    'count'      => $rolesCount,
                ],
                'permissions' => [
                    'updated_at' => $permissionsUpdatedAt ? \Carbon\Carbon::parse($permissionsUpdatedAt)->toIso8601String() : null,
                    'count'      => $permissionsCount,
                ],
                'users' => [
                    'updated_at' => $usersUpdatedAt ? \Carbon\Carbon::parse($usersUpdatedAt)->toIso8601String() : null,
                    'count'      => $usersCount,
                ],
                'entrepots' => [
                    'updated_at' => $entrepotsUpdatedAt ? \Carbon\Carbon::parse($entrepotsUpdatedAt)->toIso8601String() : null,
                    'count'      => $entrepotsCount,
                ],
                'categories_produits' => [
                    'updated_at' => $categoriesUpdatedAt ? \Carbon\Carbon::parse($categoriesUpdatedAt)->toIso8601String() : null,
                    'count'      => $categoriesCount,
                ],
                'produits' => [
                    'updated_at' => $produitsUpdatedAt ? \Carbon\Carbon::parse($produitsUpdatedAt)->toIso8601String() : null,
                    'count'      => $produitsCount,
                ],
                'variantes_produits' => [
                    'updated_at' => $variantesUpdatedAt ? \Carbon\Carbon::parse($variantesUpdatedAt)->toIso8601String() : null,
                    'count'      => $variantesCount,
                ],
                // stocks doit toujours être synchronisé APRÈS mouvements_stock (cause → effet)
                'mouvements_stock' => [
                    'updated_at' => $mouvementsUpdatedAt ? \Carbon\Carbon::parse($mouvementsUpdatedAt)->toIso8601String() : null,
                    'count'      => $mouvementsCount,
                ],
                'stocks' => [
                    'updated_at' => $stocksUpdatedAt ? \Carbon\Carbon::parse($stocksUpdatedAt)->toIso8601String() : null,
                    'count'      => $stocksCount,
                ],
                'clients' => [
                    'updated_at' => $clientsUpdatedAt ? \Carbon\Carbon::parse($clientsUpdatedAt)->toIso8601String() : null,
                    'count'      => $clientsCount,
                ],
                'sessions_caisse' => [
                    'updated_at' => $sessionsUpdatedAt ? \Carbon\Carbon::parse($sessionsUpdatedAt)->toIso8601String() : null,
                    'count'      => $sessionsCount,
                ],
                'ventes' => [
                    'updated_at' => $ventesUpdatedAt ? \Carbon\Carbon::parse($ventesUpdatedAt)->toIso8601String() : null,
                    'count'      => $ventesCount,
                ],
            ],
        ]);
    }
}
