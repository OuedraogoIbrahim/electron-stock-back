<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Session d'inventaire physique.
 *
 * @property int              $id
 * @property int              $entreprise_id
 * @property int              $entrepot_id
 * @property int|null         $categorie_id
 * @property string           $statut  — brouillon | en_cours | termine | valide | annule
 * @property int              $user_id
 * @property \Carbon\Carbon   $date_ouverture
 * @property \Carbon\Carbon|null $date_cloture
 */
#[Fillable(['entreprise_id', 'id_local', 'entrepot_id', 'categorie_id', 'statut', 'user_id', 'date_ouverture', 'date_cloture'])]
class Inventaire extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected function casts(): array
    {
        return [
            'date_ouverture' => 'datetime',
            'date_cloture'   => 'datetime',
        ];
    }

    public function entrepot(): BelongsTo
    {
        return $this->belongsTo(Entrepot::class);
    }

    public function categorie(): BelongsTo
    {
        return $this->belongsTo(CategorieProduit::class, 'categorie_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(LigneInventaire::class);
    }

    /** Indique si la session est encore modifiable. */
    public function estModifiable(): bool
    {
        return in_array($this->statut, ['brouillon', 'en_cours']);
    }
}
