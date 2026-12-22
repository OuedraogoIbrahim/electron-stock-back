<?php

namespace App\Http\Controllers\Api\Entreprise\Utilisateur;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\ExisteDansEntreprise;
use App\Services\PlanService;
use App\Traits\Auditable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UtilisateurController extends Controller
{
    use Auditable;

    public function __construct(private readonly PlanService $plans)
    {
    }

    /**
     * GET /entreprise/utilisateurs
     * Liste paginée des utilisateurs de l'entreprise connectée.
     */
    public function index(Request $request): JsonResponse
    {
        $query = User::where('entreprise_id', $request->user()->entreprise_id)
            ->with('role');

        if ($request->filled('updated_since')) {
            $query->where('updated_at', '>=', $request->string('updated_since'));
        }

        $utilisateurs = $query->paginate(15);

        return response()->json([
            'data' => $utilisateurs,
        ]);
    }

    /**
     * POST /entreprise/utilisateurs
     * Crée un utilisateur dans l'entreprise connectée.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nom'       => 'required|string|max:100',
            'prenom'    => 'nullable|string|max:100',
            'email'     => 'nullable|email|unique:users,email',
            'telephone' => 'nullable|string|unique:users,telephone',
            'password'  => 'required|string|min:8',
            'role_id'   => ['required', new ExisteDansEntreprise('roles')],
        ]);

        // Email OU téléphone obligatoire
        if (empty($validated['email']) && empty($validated['telephone'])) {
            return response()->json([
                'message' => 'Email ou téléphone est obligatoire.',
                'errors'  => ['identifiant' => ['Au moins un identifiant (email ou téléphone) est requis.']],
            ], 422);
        }

        $actifs = User::where('entreprise_id', $request->user()->entreprise_id)
            ->where('actif', true)
            ->count();
        $erreurLimite = $this->plans->controlerLimite(
            (int) $request->user()->entreprise_id,
            'utilisateurs',
            $actifs,
        );

        if ($erreurLimite !== null) {
            return response()->json($erreurLimite, 403);
        }

        // Forcer l'entreprise de l'utilisateur connecté
        $validated['entreprise_id'] = $request->user()->entreprise_id;

        $utilisateur = User::create($validated);

        static::logSuccess('create', 'User', $utilisateur->id, null, $utilisateur->toArray());

        return response()->json([
            'message' => 'Utilisateur créé avec succès.',
            'data'    => $utilisateur->load('role'),
        ], 201);
    }

    /**
     * GET /entreprise/utilisateurs/{id}
     * Détail d'un utilisateur de l'entreprise.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $utilisateur = User::where('entreprise_id', $request->user()->entreprise_id)
            ->with(['role.permissions'])
            ->findOrFail($id);

        return response()->json([
            'data' => $utilisateur,
        ]);
    }

    /**
     * PUT /entreprise/utilisateurs/{id}
     * Modifie un utilisateur de l'entreprise.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $utilisateur = User::where('entreprise_id', $request->user()->entreprise_id)
            ->findOrFail($id);

        $validated = $request->validate([
            'nom'       => 'sometimes|string|max:100',
            'prenom'    => 'sometimes|nullable|string|max:100',
            'email'     => ['sometimes', 'nullable', 'email', Rule::unique('users', 'email')->ignore($utilisateur->id)],
            'telephone' => ['sometimes', 'nullable', 'string', Rule::unique('users', 'telephone')->ignore($utilisateur->id)],
            'password'  => 'sometimes|nullable|string|min:8',
            'role_id'   => ['sometimes', new ExisteDansEntreprise('roles')],
            'actif'     => 'sometimes|boolean',
        ]);

        // Ne pas permettre de changer l'entreprise
        unset($validated['entreprise_id']);

        // Ne hasher que si le mot de passe est fourni
        if (empty($validated['password'])) {
            unset($validated['password']);
        }

        if (
            array_key_exists('actif', $validated)
            && (bool) $validated['actif']
            && ! $utilisateur->actif
        ) {
            $actifs = User::where('entreprise_id', $request->user()->entreprise_id)
                ->where('actif', true)
                ->count();
            $erreurLimite = $this->plans->controlerLimite(
                (int) $request->user()->entreprise_id,
                'utilisateurs',
                $actifs,
            );

            if ($erreurLimite !== null) {
                return response()->json($erreurLimite, 403);
            }
        }

        $avant = $utilisateur->toArray();
        $utilisateur->update($validated);

        static::logSuccess('update', 'User', $utilisateur->id, $avant, $utilisateur->fresh()->toArray());

        return response()->json([
            'message' => 'Utilisateur mis à jour.',
            'data'    => $utilisateur->fresh()->load('role'),
        ]);
    }

    /**
     * DELETE /entreprise/utilisateurs/{id}
     * Désactive un utilisateur (soft disable via actif = false).
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $authUser    = $request->user();
        $utilisateur = User::where('entreprise_id', $authUser->entreprise_id)
            ->findOrFail($id);

        // Empêcher un utilisateur de se désactiver lui-même
        if ($authUser->id === $utilisateur->id) {
            return response()->json([
                'message' => 'Vous ne pouvez pas désactiver votre propre compte.',
            ], 403);
        }

        // Empêcher la suppression du dernier admin actif
        $estAdmin          = $utilisateur->role?->slug === 'admin';
        $nbAdminsActifs    = User::where('entreprise_id', $authUser->entreprise_id)
            ->whereHas('role', fn ($q) => $q->where('slug', 'admin'))
            ->where('actif', true)
            ->count();

        if ($estAdmin && $nbAdminsActifs <= 1) {
            return response()->json([
                'message' => 'Impossible de désactiver le dernier administrateur actif.',
            ], 403);
        }

        $avant = $utilisateur->toArray();
        $utilisateur->update(['actif' => false]);

        static::logSuccess('delete', 'User', $utilisateur->id, $avant, $utilisateur->fresh()->toArray());

        return response()->json([
            'message' => 'Utilisateur désactivé.',
        ]);
    }
}
