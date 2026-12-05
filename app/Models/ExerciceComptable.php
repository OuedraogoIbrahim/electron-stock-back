<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'entreprise_id', 'user_id', 'date_debut', 'date_fin', 'statut', 'capital_initial', 'report_a_nouveau',
    'resultat_net', 'date_ouverture', 'date_cloture', 'version', 'cloture',
])]
class ExerciceComptable extends Model
{
    use BelongsToEntreprise;

    protected $table = 'exercices_comptables';

    public function soldes(): HasMany
    {
        return $this->hasMany(SoldeOuverture::class)->orderBy('compte_syscohada');
    }

    protected function casts(): array
    {
        return [
            'date_debut' => 'immutable_date:Y-m-d',
            'date_fin' => 'immutable_date:Y-m-d',
            'capital_initial' => 'decimal:2',
            'report_a_nouveau' => 'decimal:2',
            'resultat_net' => 'decimal:2',
            'date_ouverture' => 'immutable_datetime',
            'date_cloture' => 'immutable_datetime',
            'version' => 'integer',
            'cloture' => 'array',
        ];
    }
}
