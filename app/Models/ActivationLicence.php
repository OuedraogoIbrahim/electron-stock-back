<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'entreprise_id',
    'machine_id',
    'nom_machine',
    'version_app',
    'derniere_connexion_at',
])]
class ActivationLicence extends Model
{
    protected $table = 'activations_licence';

    protected function casts(): array
    {
        return [
            'derniere_connexion_at' => 'datetime',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }
}
