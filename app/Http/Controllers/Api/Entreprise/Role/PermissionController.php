<?php

namespace App\Http\Controllers\Api\Entreprise\Role;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use Illuminate\Http\JsonResponse;

class PermissionController extends Controller
{
    /**
     * GET /entreprise/permissions
     * Liste toutes les permissions disponibles (pour construire l'UI de gestion des rôles).
     */
    public function index(): JsonResponse
    {
        $permissions = Permission::orderBy('module')->orderBy('nom')->get();

        return response()->json([
            'data' => $permissions,
        ]);
    }
}
