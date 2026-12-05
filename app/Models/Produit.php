<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'entreprise_id', 'id_local', 'categorie_id', 'nom', 'description', 'code_barre',
    'unite_mesure', 'prix_achat', 'prix_vente', 'taux_tva', 'photo', 'a_variantes',
    'seuil_alerte_stock', 'actif',
])]
class Produit extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected function casts(): array
    {
        return [
            'prix_achat'   => 'decimal:2',
            'prix_vente'   => 'decimal:2',
            'taux_tva'     => 'decimal:2',
            'a_variantes'  => 'boolean',
            // 'actif'        => 'boolean',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function categorie(): BelongsTo
    {
        return $this->belongsTo(CategorieProduit::class, 'categorie_id');
    }

    public function variantes(): HasMany
    {
        return $this->hasMany(VarianteProduit::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(Stock::class);
    }

    /**
     * Quantité totale tous entrepôts confondus.
     */
    public function quantiteTotale(): int
    {
        return (int) $this->stocks()->sum('quantite');
    }
}
