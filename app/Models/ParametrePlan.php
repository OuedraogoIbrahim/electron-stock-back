<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'plan',
    'prix_1_mois',
    'prix_6_mois',
    'prix_12_mois',
    'entrepots',
    'utilisateurs',
    'messages_ia_mois',
    'essai_jours',
])]
class ParametrePlan extends Model
{
    protected $table = 'parametres_plans';

    protected $primaryKey = 'plan';

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'prix_1_mois' => 'integer',
            'prix_6_mois' => 'integer',
            'prix_12_mois' => 'integer',
            'entrepots' => 'integer',
            'utilisateurs' => 'integer',
            'messages_ia_mois' => 'integer',
            'essai_jours' => 'integer',
        ];
    }
}
