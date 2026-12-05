<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'entreprise_id', 'user_id', 'id_local', 'numero', 'libelle', 'compte_syscohada',
    'date_acquisition', 'date_mise_en_service', 'valeur_acquisition', 'valeur_residuelle', 'duree_mois', 'annulee',
])]
class Immobilisation extends Model
{
    use BelongsToEntreprise;

    public function amortissements(): HasMany
    {
        return $this->hasMany(Amortissement::class);
    }

    protected function casts(): array
    {
        return [
            'date_acquisition' => 'immutable_date:Y-m-d',
            'date_mise_en_service' => 'immutable_date:Y-m-d',
            'valeur_acquisition' => 'decimal:2',
            'valeur_residuelle' => 'decimal:2',
            'duree_mois' => 'integer',
            'annulee' => 'boolean',
        ];
    }
}
