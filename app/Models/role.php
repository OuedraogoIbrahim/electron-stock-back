<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['entreprise_id', 'nom', 'slug', 'description', 'est_systeme'])]
class Role extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected function casts(): array
    {
        return [
            'est_systeme' => 'boolean',
        ];
    }

    /**
     * Un rôle système est partagé par toutes les entreprises.
     *
     * `roles.entreprise_id` est nullable **à dessein** : `NULL` désigne un rôle
     * prédéfini (« Administrateur », « Magasinier », « Vendeur », « Comptable »),
     * commun à tout le monde, comme le documente la migration
     * `0001_00_20_225313_create_roles_table`. Sans cette dérogation, le global
     * scope de B6 masquerait ces quatre lignes et plus aucun utilisateur ne
     * pourrait recevoir de rôle.
     */
    public function entrepriseNulleEstPartagee(): bool
    {
        return true;
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(
            Permission::class,
            'role_permissions'
        )->withTimestamps();
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}