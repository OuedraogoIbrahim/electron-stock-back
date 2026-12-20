<?php

namespace App\Http\Controllers\Api\Entreprise\Auth;

use App\Http\Controllers\Controller;
use App\Models\CategorieDepense;
use App\Models\CompteTresorerie;
use App\Models\Configuration;
use App\Models\Entreprise;
use App\Models\Entrepot;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\LicenceService;
use App\Traits\Auditable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    use Auditable;

    /**
     * POST /entreprise/login
     * Connexion par email OU téléphone + mot de passe.
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'identifiant' => 'required|string',
            'password'    => 'required|string',
        ]);

        $user = User::findForAuth($request->identifiant);

        // Utilisateur introuvable ou mot de passe incorrect
        if (! $user || ! Hash::check($request->password, $user->password)) {
            static::logFailure('login', 'User', null, $user?->entreprise_id);

            return response()->json([
                'message' => 'Identifiants incorrects.',
            ], 401);
        }

        // Compte désactivé
        if (! $user->actif) {
            static::logFailure('login', 'User', $user->id, $user->entreprise_id);

            return response()->json([
                'message' => 'Compte désactivé. Contactez votre administrateur.',
            ], 403);
        }

        // Mise à jour des infos de connexion
        $user->update([
            'dernier_login_at' => now(),
            'dernier_login_ip' => $request->ip(),
        ]);

        // Génération du token Sanctum
        $token = $user->createToken('access_token')->plainTextToken;

        static::logSuccess('login', 'User', $user->id, null, null, $user->entreprise_id);

        return response()->json([
            'message' => 'Connexion réussie.',
            'data'    => [
                'user'          => $user->load(['role.permissions', 'entreprise']),
                'configuration' => $user->entreprise?->configuration,
                'token'         => $token,
            ],
        ]);
    }

    /**
     * POST /entreprise/logout
     * Révoque le token courant.
     */
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        static::logSuccess('logout', 'User', $user->id);

        $user->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Déconnexion réussie.',
        ]);
    }

    /**
     * POST /entreprise/refresh
     * Révoque l'ancien token et génère un nouveau (Sanctum stateless).
     */
    public function refresh(Request $request): JsonResponse
    {
        $user = $request->user();

        // Révoque le token actuel
        $user->currentAccessToken()->delete();

        // Crée un nouveau token
        $token = $user->createToken('access_token')->plainTextToken;

        static::logSuccess('refresh', 'User', $user->id);

        return response()->json([
            'message' => 'Token renouvelé.',
            'data'    => [
                'token' => $token,
            ],
        ]);
    }

    /**
     * GET /entreprise/me
     * Retourne l'utilisateur connecté avec rôle + permissions + entreprise.
     */
    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $request->user()->load(['role.permissions', 'entreprise']),
        ]);
    }

    /**
     * POST /entreprise/change-password
     * Modifier le mot de passe de l'utilisateur connecté.
     */
    public function changePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => 'required|string',
            'new_password'     => 'required|string|min:8|confirmed',
        ]);

        $user = $request->user();

        // Vérifier l'ancien mot de passe
        if (! Hash::check($request->current_password, $user->password)) {
            static::logFailure('change_password', 'User', $user->id, $user->entreprise_id);

            return response()->json([
                'message' => 'Le mot de passe actuel est incorrect.',
                'errors'  => [
                    'current_password' => ['Le mot de passe actuel ne correspond pas à nos enregistrements.']
                ]
            ], 422);
        }

        $avant = $user->toArray();

        // Mettre à jour le mot de passe (le cast Hashed hashes automatiquement)
        $user->update([
            'password' => $request->new_password
        ]);

        static::logSuccess('change_password', 'User', $user->id, $avant, $user->fresh()->toArray());

        return response()->json([
            'message' => 'Votre mot de passe a été modifié avec succès.'
        ]);
    }

    /**
     * POST /entreprise/register
     * Inscription : crée l'entreprise, sa configuration par défaut, et le compte admin.
     * Tout est exécuté dans une transaction atomique.
     */
    public function register(Request $request): JsonResponse
    {
        $request->validate([
            // Entreprise
            'entreprise_nom'       => 'required|string|max:150',
            'entreprise_telephone' => 'nullable|string|max:20',
            'entreprise_email'     => 'nullable|email|max:150',
            'entreprise_adresse'   => 'nullable|string|max:255',

            // Compte admin
            'nom'       => 'required|string|max:100',
            'prenom'    => 'nullable|string|max:100',
            'email'     => 'nullable|email|unique:users,email',
            'telephone' => 'nullable|string|unique:users,telephone',
            'password'  => 'required|string|min:8|confirmed',
        ]);

        // Email OU téléphone admin obligatoire
        if (empty($request->email) && empty($request->telephone)) {
            return response()->json([
                'message' => 'Email ou téléphone de l\'administrateur est obligatoire.',
                'errors'  => ['identifiant' => ['Au moins un identifiant (email ou téléphone) est requis.']],
            ], 422);
        }

        $result = DB::transaction(function () use ($request) {
            // 1. Créer l'entreprise
            $entreprise = Entreprise::create([
                'nom'       => $request->entreprise_nom,
                'telephone' => $request->entreprise_telephone,
                'email'     => $request->entreprise_email,
                'adresse'   => $request->entreprise_adresse,
                'actif'     => true,
            ]);

            // 2. Créer la configuration par défaut
            Configuration::create([
                'entreprise_id'                       => $entreprise->id,
                'mode_authentification_hors_ligne'    => 'souple',
                'duree_tolerance_token_expire_heures' => 24,
                'devise_defaut'                       => 'XOF',
                'format_date'                         => 'DD/MM/YYYY',
                'seuil_alerte_stock_defaut'           => 10,
                'methode_valorisation_stock'          => 'CMP',
                // Valeur posée explicitement : la colonne est en `default(true)` en base
                // (migration 2026_07_28_204951), si bien que toute entreprise créée ici
                // sans ce champ autorisait le stock négatif — l'inverse du défaut côté
                // client (`CREATE TABLE ... DEFAULT 0`) et du garde-fou de la caisse, qui
                // refuse dès que la valeur n'est pas explicitement à 1. On converge sur
                // le choix prudent : la vente à découvert doit être activée sciemment (F14).
                'autoriser_stock_negatif'             => false,
            ]);

            // 3. Créer le rôle admin pour cette entreprise
            $roleAdmin = Role::create([
                'entreprise_id' => $entreprise->id,
                'nom'           => 'Administrateur',
                'slug'          => 'admin',
                'description'   => 'Accès complet à l\'espace entreprise.',
                'est_systeme'   => true,
            ]);
            $roleAdmin->permissions()->sync(Permission::pluck('id'));

            // 4. Créer le compte administrateur
            $admin = User::create([
                'entreprise_id' => $entreprise->id,
                'role_id'       => $roleAdmin->id,
                'nom'           => $request->nom,
                'prenom'        => $request->prenom,
                'email'         => $request->email,
                'telephone'     => $request->telephone,
                'password'      => $request->password,
                'actif'         => true,
            ]);

            // 5. Créer l'entrepôt principal par défaut
            Entrepot::create([
                'entreprise_id' => $entreprise->id,
                'nom'           => 'Entrepôt principal',
                'est_principal' => true,
                'actif'         => true,
            ]);

            // 6. Créer les catégories de dépenses SYSCOHADA et comptes de trésorerie par défaut
            CategorieDepense::creerCategoriesParDefaut($entreprise->id);
            CompteTresorerie::creerComptesParDefaut($entreprise->id);

            // 7. Licence d'essai automatique
            app(LicenceService::class)->creerEssai($entreprise);

            return [$entreprise, $admin];
        });

        [$entreprise, $admin] = $result;

        // Logger la création
        static::journaliser(
            action: 'register',
            entiteType: 'Entreprise',
            entiteId: $entreprise->id,
            apres: $entreprise->toArray(),
            statut: 'success',
            entrepriseId: $entreprise->id,
        );

        // Générer le token Sanctum pour le nouvel admin
        $token = $admin->createToken('access_token')->plainTextToken;

        return response()->json([
            'message' => 'Inscription réussie. Bienvenue !',
            'data'    => [
                'entreprise'    => $entreprise,
                'configuration' => $entreprise->configuration,
                'user'          => $admin->load(['role.permissions', 'entreprise']),
                'token'         => $token,
            ],
        ], 201);
    }
}
