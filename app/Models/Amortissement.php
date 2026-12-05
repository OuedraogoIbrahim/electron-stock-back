<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'entreprise_id', 'immobilisation_id', 'periode_debut', 'periode_fin',
    'dotation', 'cumul', 'valeur_nette_comptable', 'user_id',
])]
class Amortissement extends Model
{
    use BelongsToEntreprise;

    public function immobilisation(): BelongsTo
    {
        return $this->belongsTo(Immobilisation::class);
    }

    protected function casts(): array
    {
        return [
            'periode_debut' => 'immutable_date:Y-m-d',
            'periode_fin' => 'immutable_date:Y-m-d',
            'dotation' => 'decimal:2',
            'cumul' => 'decimal:2',
            'valeur_nette_comptable' => 'decimal:2',
        ];
    }
}
