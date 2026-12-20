<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\SuperAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Authentification du super administrateur.
 *
 * Le compte est créé uniquement via `SuperAdminSeeder` (aucune route de
 * création ni d'initialisation n'est exposée).
 */
class AuthSuperAdminController extends Controller
{
    /**
     * POST /superadmin/login
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $admin = SuperAdmin::where('email', $request->email)->first();

        if (! $admin || ! Hash::check($request->password, $admin->password)) {
            return response()->json(['message' => 'Identifiants incorrects.'], 401);
        }

        if (! $admin->actif) {
            return response()->json(['message' => 'Compte désactivé.'], 403);
        }

        $admin->update([
            'dernier_login_at' => now(),
            'dernier_login_ip' => $request->ip(),
        ]);

        $token = $admin->createToken('superadmin_token')->plainTextToken;

        return response()->json([
            'message' => 'Connexion réussie.',
            'data' => [
                'admin' => $admin->fresh(),
                'token' => $token,
            ],
        ]);
    }

    /**
     * POST /superadmin/logout
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Déconnexion réussie.']);
    }

    /**
     * GET /superadmin/me
     */
    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $request->user(),
        ]);
    }
}
