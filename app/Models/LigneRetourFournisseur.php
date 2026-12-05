<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['ligne_reception_fournisseur_id', 'quantite'])]
class LigneRetourFournisseur extends Model
{
    protected $table = 'lignes_retour_fournisseur';

    public $timestamps = false;

    public function ligneReception(): BelongsTo
    {
        return $this->belongsTo(LigneReceptionFournisseur::class, 'ligne_reception_fournisseur_id');
    }
}
