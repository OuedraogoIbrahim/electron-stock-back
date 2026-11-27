<?php

namespace App\Http\Controllers\Api\Entreprise\Role;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Traits\Auditable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RoleController extends Controller
{
    use Auditable;

    /**
     * GET /entreprise/roles
     * Liste des rôles système + rôles personnalisés de l'entreprise.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Role::with('permissions')
            ->where(function ($query) use ($request) {
                $query->where('est_systeme', true)
                      ->orWhere('entreprise_id', $request->user()->entreprise_id);
            });

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        $roles = $query->get();

        return response()->json([
            'data' => $roles,
        ]);
    }

    /**
     * POST /entreprise/roles
     * Crée un rôle personnalisé pour l'entreprise connectée.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nom'         => 'required|string|max:100',
            'description' => 'nullable|string',
            'permissions' => 'nullable|array',
            'permissions.*' => 'exists:permissions,id',
        ]);

        $role = Role::create([
            'entreprise_id' => $request->user()->entreprise_id,
            'nom'           => $validated['nom'],
            'slug'          => Str::slug($validated['nom']),
            'description'   => $validated['description'] ?? null,
            'est_systeme'   => false,
        ]);

        // Sync des permissions
        if (! empty($validated['permissions'])) {
            $role->permissions()->sync($validated['permissions']);
        }

        static::logSuccess('create', 'Role', $role->id, null, $role->load('permissions')->toArray());

        return response()->json([
            'message' => 'Rôle créé avec succès.',
            'data'    => $role->load('permissions'),
        ], 201);
    }

    /**
     * GET /entreprise/roles/{id}
     * Détail d'un rôle avec ses permissions.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $role = Role::with('permissions')
            ->where(function ($query) use ($request) {
                $query->where('est_systeme', true)
                      ->orWhere('entreprise_id', $request->user()->entreprise_id);
            })
            ->findOrFail($id);

        return response()->json([
            'data' => $role,
        ]);
    }

    /**
     * PUT /entreprise/roles/{id}
     * Modifie un rôle personnalisé (interdit sur les rôles système).
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $role = Role::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        if ($role->est_systeme) {
            return response()->json([
                'message' => 'Les rôles système ne peuvent pas être modifiés.',
            ], 403);
        }

        $validated = $request->validate([
            'nom'           => 'sometimes|string|max:100',
            'description'   => 'sometimes|nullable|string',
            'permissions'   => 'sometimes|array',
            'permissions.*' => 'exists:permissions,id',
        ]);

        $avant = $role->load('permissions')->toArray();

        $role->update([
            'nom'         => $validated['nom'] ?? $role->nom,
            'slug'        => isset($validated['nom']) ? Str::slug($validated['nom']) : $role->slug,
            'description' => $validated['description'] ?? $role->description,
        ]);

        // Sync des permissions si fournies
        if (array_key_exists('permissions', $validated)) {
            $role->permissions()->sync($validated['permissions']);
        }

        static::logSuccess('update', 'Role', $role->id, $avant, $role->fresh()->load('permissions')->toArray());

        return response()->json([
            'message' => 'Rôle mis à jour.',
            'data'    => $role->fresh()->load('permissions'),
        ]);
    }

    /**
     * DELETE /entreprise/roles/{id}
     * Supprime un rôle personnalisé (interdit si système ou utilisateurs rattachés).
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $role = Role::where('entreprise_id', $request->user()->entreprise_id)
            ->withCount('users')
            ->findOrFail($id);

        if ($role->est_systeme) {
            return response()->json([
                'message' => 'Les rôles système ne peuvent pas être supprimés.',
            ], 403);
        }

        if ($role->users_count > 0) {
            return response()->json([
                'message' => 'Ce rôle est encore attribué à des utilisateurs. Réassignez-les avant de supprimer ce rôle.',
            ], 409);
        }

        $avant = $role->load('permissions')->toArray();
        $role->delete();

        static::logSuccess('delete', 'Role', $id, $avant);

        return response()->json([
            'message' => 'Rôle supprimé.',
        ]);
    }
}
