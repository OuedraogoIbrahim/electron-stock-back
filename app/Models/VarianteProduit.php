<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['produit_id', 'id_local', 'nom', 'code_barre', 'attributs', 'prix_achat', 'prix_vente', 'actif'])]
class VarianteProduit extends Model
{
    use HasFactory;

    protected $table = 'variantes_produits';

    protected function casts(): array
    {
        return [
            'attributs'  => 'array',
            'prix_achat' => 'decimal:2',
            'prix_vente' => 'decimal:2',
            'actif'      => 'boolean',
        ];
    }

    public function produit(): BelongsTo
    {
        return $this->belongsTo(Produit::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(Stock::class, 'variante_id');
    }

    /**
     * Prix d'achat effectif : propre à la variante, ou hérité du produit parent.
     */
    public function prixAchatEffectif(): float
    {
        return (float) ($this->prix_achat ?? $this->produit->prix_achat);
    }

    /**
     * Prix de vente effectif : propre à la variante, ou hérité du produit parent.
     */
    public function prixVenteEffectif(): float
    {
        return (float) ($this->prix_vente ?? $this->produit->prix_vente);
    }
}
