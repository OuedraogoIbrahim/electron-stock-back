<?php

namespace App\Http\Middleware;

use App\Models\SuperAdmin;
use Closure;
use Illuminate\Http\Request;

/**
 * Garantit que le porteur du jeton est bien un compte de la table
 * `super_admins`, et non un utilisateur d'entreprise.
 *
 * Le guard Sanctum identifie un `tokenable` sans filtrer sa classe : sans ce
 * contrôle, un jeton d'utilisateur d'entreprise pourrait atteindre les routes
 * d'administration.
 */
class SuperAdminOnly
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (! $request->user() instanceof SuperAdmin) {
            return response()->json([
                'message' => "Accès réservé au super administrateur.",
                'error' => 'SUPERADMIN_REQUIRED',
            ], 403);
        }

        return $next($request);
    }
}
