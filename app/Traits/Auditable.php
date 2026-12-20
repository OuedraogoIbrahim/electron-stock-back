<?php

namespace App\Traits;

use App\Models\JournalActivite;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

trait Auditable
{
    /**
     * Enregistre une action dans le journal d'activité.
     *
     * @param  string       $action       Ex: 'login', 'create', 'update', 'delete', 'logout'
     * @param  string|null  $entiteType   Nom du modèle concerné. Ex: 'User', 'Role'
     * @param  int|null     $entiteId     ID de l'entité concernée
     * @param  array|null   $avant        Valeurs avant modification (snapshot)
     * @param  array|null   $apres        Valeurs après modification (snapshot)
     * @param  string       $statut       'success' ou 'failure'
     * @param  int|null     $entrepriseId Forcé si l'utilisateur n'est pas encore connecté (ex: login échoué)
     */
    public static function journaliser(
        string $action,
        ?string $entiteType = null,
        ?int $entiteId = null,
        ?array $avant = null,
        ?array $apres = null,
        string $statut = 'success',
        ?int $entrepriseId = null,
    ): void {
        $user = Auth::user();
        $entrepriseIdEffectif = $entrepriseId ?? optional($user)->entreprise_id;

        // Le journal est multi-tenant : sans entreprise résolue (ex. identifiant
        // inconnu lors d'un login échoué), on n'insère rien plutôt que de violer
        // la contrainte NOT NULL sur `entreprise_id`.
        if (! $entrepriseIdEffectif) {
            return;
        }

        JournalActivite::create([
            'entreprise_id' => $entrepriseIdEffectif,
            'user_id'       => optional($user)->id,
            'action'        => $action,
            'entite_type'   => $entiteType,
            'entite_id'     => $entiteId,
            'valeurs_avant' => $avant,
            'valeurs_apres' => $apres,
            'ip_adresse'    => Request::ip(),
            'statut'        => $statut,
        ]);
    }

    /**
     * Raccourci pour logger un succès.
     */
    public static function logSuccess(
        string $action,
        ?string $entiteType = null,
        ?int $entiteId = null,
        ?array $avant = null,
        ?array $apres = null,
        ?int $entrepriseId = null,
    ): void {
        static::journaliser($action, $entiteType, $entiteId, $avant, $apres, 'success', $entrepriseId);
    }

    /**
     * Raccourci pour logger un échec (ex: tentative de login invalide).
     */
    public static function logFailure(
        string $action,
        ?string $entiteType = null,
        ?int $entiteId = null,
        ?int $entrepriseId = null,
    ): void {
        static::journaliser($action, $entiteType, $entiteId, null, null, 'failure', $entrepriseId);
    }
}
