<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Middleware CheckPermission
 *
 * Usage dans les routes :
 *   ->middleware('permission:code.action')
 *   ->middleware('permission:code.action|code.autre')  // OU logique
 *
 * Seul l'administrateur (slug = 'admin') bypass toutes les vérifications.
 */
class CheckPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): mixed
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'message' => 'Non authentifié.',
            ], 401);
        }

        // Charger le rôle si pas encore chargé
        $user->loadMissing('role');

        // Seul l'administrateur de l'entreprise bypass les permissions. Les
        // autres rôles système restent soumis à leurs droits explicites.
        if ($user->estAdministrateur()) {
            return $next($request);
        }

        // Vérifier si le user possède au moins une des permissions requises
        foreach ($permissions as $permission) {
            if ($user->hasPermission($permission)) {
                return $next($request);
            }
        }

        // Construire un message lisible
        $permissionList = implode(', ', $permissions);

        return response()->json([
            'message' => "Accès refusé. Permission(s) requise(s) : {$permissionList}.",
            'error'   => 'PERMISSION_DENIED',
            'required_permissions' => $permissions,
        ], 403);
    }
}
