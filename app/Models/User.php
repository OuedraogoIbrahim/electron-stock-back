<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable([
    'entreprise_id',
    'role_id',
    'nom',
    'prenom',
    'email',
    'telephone',
    'password',
    'actif',
    'dernier_login_at',
    'dernier_login_ip',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use BelongsToEntreprise, HasFactory, Notifiable, HasApiTokens;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'actif' => 'boolean',
            'dernier_login_at' => 'datetime',
        ];
    }

    /**
     * L'entreprise à laquelle appartient l'utilisateur.
     */
    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    /**
     * Le rôle de l'utilisateur.
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * Indique si l'utilisateur possède le rôle administrateur de l'entreprise.
     */
    public function estAdministrateur(): bool
    {
        $this->loadMissing('role');

        return $this->role?->slug === 'admin';
    }

    /**
     * Vérifie si l'utilisateur possède une permission donnée (via son rôle).
     */
    public function hasPermission(string $code): bool
    {
        return (bool) $this->role
            ?->permissions()
            ->where('code', $code)
            ->exists();
    }

    /**
     * Récupère l'identifiant utilisé pour l'authentification (email ou téléphone).
     * Utile pour le login unifié email/téléphone.
     */
    public static function findForAuth(string $identifiant): ?self
    {
        return self::where('email', $identifiant)
            ->orWhere('telephone', $identifiant)
            ->first();
    }
}
