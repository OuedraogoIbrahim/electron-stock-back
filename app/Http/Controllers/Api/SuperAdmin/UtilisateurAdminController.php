<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Entreprise;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;

/**
 * Gestion des utilisateurs des entreprises par le superadmin : liste et
 * réinitialisation de mot de passe. Le mot de passe généré n'est retourné
 * qu'une seule fois, dans la réponse du reset, et n'est jamais persisté en
 * clair.
 */
class UtilisateurAdminController extends Controller
{
    /**
     * GET /superadmin/entreprises/{entreprise}/utilisateurs
     */
    public function index(Entreprise $entreprise): JsonResponse
    {
        $utilisateurs = User::withoutGlobalScopes()
            ->where('entreprise_id', $entreprise->id)
            ->with('role')
            ->orderByDesc('actif')
            ->orderBy('nom')
            ->orderBy('prenom')
            ->get()
            ->map(fn (User $utilisateur) => [
                'id' => $utilisateur->id,
                'nom' => $utilisateur->nom,
                'prenom' => $utilisateur->prenom,
                'email' => $utilisateur->email,
                'telephone' => $utilisateur->telephone,
                'actif' => (bool) $utilisateur->actif,
                'role' => $utilisateur->role ? [
                    'id' => $utilisateur->role->id,
                    'nom' => $utilisateur->role->nom,
                    'slug' => $utilisateur->role->slug,
                ] : null,
                'dernier_login_at' => $utilisateur->dernier_login_at?->toIso8601String(),
                'cree_le' => $utilisateur->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'data' => $utilisateurs,
            'meta' => ['total' => $utilisateurs->count()],
        ]);
    }

    /**
     * POST /superadmin/entreprises/{entreprise}/utilisateurs/{utilisateur}/reset-password
     *
     * Génère un mot de passe temporaire, le retourne une seule fois et révoque
     * les jetons d'API existants de l'utilisateur. Aucune valeur n'est stockée
     * en clair ni exposée par une autre route.
     */
    public function resetPassword(Entreprise $entreprise, int $utilisateur): JsonResponse
    {
        $compte = User::withoutGlobalScopes()
            ->where('entreprise_id', $entreprise->id)
            ->find($utilisateur);

        if (! $compte) {
            return response()->json([
                'message' => "Utilisateur introuvable dans cette entreprise.",
                'error' => 'UTILISATEUR_INTROUVABLE',
            ], 404);
        }

        $motDePasse = $this->genererMotDePasseTemporaire();

        $compte->forceFill(['password' => Hash::make($motDePasse)])->save();
        $compte->tokens()->delete();

        return response()->json([
            'message' => 'Mot de passe réinitialisé.',
            'data' => [
                'utilisateur' => [
                    'id' => $compte->id,
                    'nom' => $compte->nom,
                    'prenom' => $compte->prenom,
                    'email' => $compte->email,
                ],
                'mot_de_passe_temporaire' => $motDePasse,
                'expire_apres_copie' => true,
            ],
        ]);
    }

    /**
     * Mot de passe temporaire robuste : 18 caractères issus d'un alphabet
     * excluant les caractères ambigus (0/O, 1/l/I) pour faciliter la
     * transmission orale ou manuscrite.
     */
    private function genererMotDePasseTemporaire(): string
    {
        $groupes = [
            'ABCDEFGHJKLMNPQRSTUVWXYZ',
            'abcdefghijkmnopqrstuvwxyz',
            '23456789',
            '!@#$%&*?',
        ];
        $alphabet = implode('', $groupes);
        $motDePasse = [];

        foreach ($groupes as $groupe) {
            $motDePasse[] = $groupe[random_int(0, strlen($groupe) - 1)];
        }

        while (count($motDePasse) < 18) {
            $motDePasse[] = $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        for ($i = count($motDePasse) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$motDePasse[$i], $motDePasse[$j]] = [$motDePasse[$j], $motDePasse[$i]];
        }

        return implode('', $motDePasse);
    }
}
