<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['id_local', 'type', 'reception_fournisseur_id', 'compte_tresorerie_id', 'user_id', 'date_operation', 'montant', 'reference'])]
class UtilisationAvoirFournisseur extends Model
{
    public const SOURCE_REMBOURSEMENT = 'remboursement_avoir_fournisseur';

    protected $table = 'utilisations_avoir_fournisseur';

    protected $hidden = ['id_local'];

    protected function casts(): array
    {
        return [
            'date_operation' => 'immutable_date:Y-m-d',
            'montant' => 'decimal:2',
            'reception_fournisseur_id' => 'integer',
            'compte_tresorerie_id' => 'integer',
        ];
    }

    public function retour(): BelongsTo
    {
        return $this->belongsTo(RetourFournisseur::class, 'retour_fournisseur_id');
    }

    public function reception(): BelongsTo
    {
        return $this->belongsTo(ReceptionFournisseur::class, 'reception_fournisseur_id');
    }

    public function compte(): BelongsTo
    {
        return $this->belongsTo(CompteTresorerie::class, 'compte_tresorerie_id');
    }
}
