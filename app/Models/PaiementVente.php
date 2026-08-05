<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'vente_id', 'mode_paiement', 'montant', 'recu_de', 'rendu', 'user_id', 'created_at',
])]
class PaiementVente extends Model
{
    use HasFactory;

    protected $table = 'paiements_vente';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'montant'  => 'decimal:2',
            'recu_de'  => 'decimal:2',
            'rendu'    => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function vente(): BelongsTo
    {
        return $this->belongsTo(Vente::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
