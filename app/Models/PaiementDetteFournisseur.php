<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'reception_fournisseur_id', 'id_local', 'montant', 'mode_paiement', 'date_paiement', 'reference', 'user_id', 'created_at',
])]
class PaiementDetteFournisseur extends Model
{
    use HasFactory;

    protected $table = 'paiements_dette_fournisseur';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'montant'       => 'decimal:2',
            'date_paiement' => 'date',
            'created_at'    => 'datetime',
        ];
    }

    public function reception(): BelongsTo
    {
        return $this->belongsTo(ReceptionFournisseur::class, 'reception_fournisseur_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
