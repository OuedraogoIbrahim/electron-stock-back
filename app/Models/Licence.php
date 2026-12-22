<?php

namespace App\Models;

use App\Services\PlanService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Licence d'abonnement rattachée à une entreprise (une seule par entreprise).
 *
 * Une licence n'utilise PAS le trait BelongsToEntreprise : elle est gérée par
 * les routes d'administration (qui doivent voir toutes les entreprises) et lue
 * explicitement par le middleware de licence.
 */
#[Fillable([
    'entreprise_id',
    'reference',
    'plan',
    'date_debut',
    'date_expiration',
    'statut',
    'revoquee_at',
    'motif_revocation',
    'derniere_verification_at',
])]
class Licence extends Model
{
    public const STATUT_ACTIVE = 'active';
    public const STATUT_REVOQUEE = 'revoquee';

    protected function casts(): array
    {
        return [
            'date_debut' => 'datetime',
            'date_expiration' => 'datetime',
            'revoquee_at' => 'datetime',
            'derniere_verification_at' => 'datetime',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function activations(): HasMany
    {
        return $this->hasMany(ActivationLicence::class, 'entreprise_id', 'entreprise_id');
    }

    public function estRevoquee(): bool
    {
        return $this->statut === self::STATUT_REVOQUEE;
    }

    public function estExpiree(): bool
    {
        return $this->date_expiration !== null
            && $this->date_expiration->isPast();
    }

    /**
     * Statut effectif de la licence : active | expiree | revoquee.
     */
    public function statutEffectif(): string
    {
        if ($this->estRevoquee()) {
            return 'revoquee';
        }

        if ($this->estExpiree()) {
            return 'expiree';
        }

        return 'active';
    }

    public function estValide(): bool
    {
        return $this->statutEffectif() === 'active';
    }

    /**
     * Nombre de jours restants avant expiration (0 si expirée).
     */
    public function joursRestants(): int
    {
        if ($this->estExpiree()) {
            return 0;
        }

        return max(0, (int) ceil(now()->diffInSeconds($this->date_expiration, false) / 86400));
    }

    /**
     * Représentation API de la licence.
     */
    public function toApiArray(): array
    {
        $statut = $this->statutEffectif();
        $plans = app(PlanService::class);
        $plan = $plans->normaliser($this->plan);

        return [
            'id' => $this->id,
            'entreprise_id' => $this->entreprise_id,
            'reference' => $this->reference,
            'plan' => $plan,
            'fonctionnalites' => $plans->fonctionnalites($plan),
            'limites' => $plans->limites($plan),
            'date_debut' => $this->date_debut?->toIso8601String(),
            'date_expiration' => $this->date_expiration?->toIso8601String(),
            'statut' => $statut,
            'valide' => $statut === 'active',
            'jours_restants' => $this->joursRestants(),
            'revoquee_at' => $this->revoquee_at?->toIso8601String(),
            'motif_revocation' => $this->motif_revocation,
            'derniere_verification_at' => $this->derniere_verification_at?->toIso8601String(),
            'creee_le' => $this->created_at?->toIso8601String(),
            'mise_a_jour_le' => $this->updated_at?->toIso8601String(),
        ];
    }
}
