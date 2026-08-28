<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Représente un lot d'achat physique en stock.
 *
 * Un lot est créé à chaque entrée (achat, réception, ajustement positif, arrivée de transfert).
 * Sa quantite_restante diminue à chaque sortie selon l'ordre FIFO ou LIFO.
 *
 * En mode CMP, les lots sont tout de même créés et consommés en FIFO pour tracking,
 * mais le coût calculé reste le CMP global — pas le prix du lot consommé.
 *
 * @property int    $id
 * @property int    $entreprise_id
 * @property int|null $mouvement_id   Référence au mouvement d'entrée (null si lot amorce)
 * @property int    $produit_id
 * @property int|null $variante_id
 * @property int    $entrepot_id
 * @property int    $quantite_initiale
 * @property int    $quantite_restante
 * @property float  $prix_achat_unitaire
 * @property \Carbon\Carbon $created_at
 */
#[Fillable([
    'entreprise_id', 'mouvement_id', 'produit_id', 'variante_id', 'entrepot_id',
    'quantite_initiale', 'quantite_restante', 'prix_achat_unitaire', 'created_at',
])]
class StockLot extends Model
{
    use BelongsToEntreprise;

    public $timestamps = false;

    protected $table = 'stock_lots';

    protected function casts(): array
    {
        return [
            'quantite_initiale'   => 'integer',
            'quantite_restante'   => 'integer',
            'prix_achat_unitaire' => 'decimal:2',
            'created_at'          => 'datetime',
        ];
    }

    public function produit(): BelongsTo
    {
        return $this->belongsTo(Produit::class);
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(VarianteProduit::class, 'variante_id');
    }

    public function entrepot(): BelongsTo
    {
        return $this->belongsTo(Entrepot::class);
    }

    public function mouvement(): BelongsTo
    {
        return $this->belongsTo(MouvementStock::class, 'mouvement_id');
    }
}
