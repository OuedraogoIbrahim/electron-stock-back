<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'entreprise_id',
    'id_local',
    'compte_tresorerie_id',
    'date_mouvement',
    'sens',
    'montant',
    'libelle',
    'type_operation',
    'source_type',
    'source_id',
    'compte_destination_id',
    'reference',
    'notes',
    'user_id',
])]
class MouvementTresorerie extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected $table = 'mouvements_tresorerie';

    protected function casts(): array
    {
        return [
            'date_mouvement' => 'date:Y-m-d',
            'montant'        => 'decimal:2',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function compte(): BelongsTo
    {
        return $this->belongsTo(CompteTresorerie::class, 'compte_tresorerie_id');
    }

    public function compteDestination(): BelongsTo
    {
        return $this->belongsTo(CompteTresorerie::class, 'compte_destination_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
