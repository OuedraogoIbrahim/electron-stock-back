<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ligne d'un inventaire physique — représente un produit/variante à compter.
 *
 * @property int      $id
 * @property int      $inventaire_id
 * @property int      $produit_id
 * @property int|null $variante_id
 * @property int      $quantite_theorique_ouverture  Snapshot à l'ouverture (indicatif)
 * @property int|null $quantite_comptee              NULL tant que non compté
 * @property bool     $ecart_confirme
 * @property int|null $user_id                       Qui a compté cette ligne
 * @property \Carbon\Carbon|null $compte_le
 */
#[Fillable([
    'inventaire_id', 'produit_id', 'variante_id',
    'quantite_theorique_ouverture', 'quantite_comptee', 'ecart_confirme',
    'user_id', 'compte_le',
])]
class LigneInventaire extends Model
{
    use HasFactory;

    protected $table = 'lignes_inventaire';

    protected function casts(): array
    {
        return [
            'ecart_confirme' => 'boolean',
            'compte_le'      => 'datetime',
        ];
    }

    public function inventaire(): BelongsTo
    {
        return $this->belongsTo(Inventaire::class);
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
