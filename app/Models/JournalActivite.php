<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'entreprise_id',
    'user_id',
    'action',
    'entite_type',
    'entite_id',
    'valeurs_avant',
    'valeurs_apres',
    'ip_adresse',
    'statut',
])]
class JournalActivite extends Model
{
    use BelongsToEntreprise;

    // Journal immuable — pas de updated_at
    const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'valeurs_avant' => 'array',
            'valeurs_apres' => 'array',
        ];
    }

    /**
     * L'entreprise associée à l'entrée du journal.
     */
    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    /**
     * L'utilisateur qui a effectué l'action (nullable si système ou login échoué).
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
