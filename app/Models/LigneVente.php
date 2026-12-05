<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'vente_id', 'produit_id', 'variante_id', 'quantite', 'prix_unitaire',
    'remise_type', 'remise_valeur', 'total_ligne', 'taux_tva', 'tva_montant', 'cout_moyen_pondere_snapshot', 'created_at',
])]
class LigneVente extends Model
{
    use HasFactory;

    protected $table = 'lignes_vente';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'quantite'                    => 'integer',
            'prix_unitaire'               => 'decimal:2',
            'remise_valeur'               => 'decimal:2',
            'total_ligne'                 => 'decimal:2',
            'taux_tva'                    => 'decimal:2',
            'tva_montant'                 => 'decimal:2',
            'cout_moyen_pondere_snapshot' => 'decimal:2',
            'created_at'                  => 'datetime',
        ];
    }

    public function vente(): BelongsTo
    {
        return $this->belongsTo(Vente::class);
    }

    public function produit(): BelongsTo
    {
        return $this->belongsTo(Produit::class);
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(VarianteProduit::class, 'variante_id');
    }
}
