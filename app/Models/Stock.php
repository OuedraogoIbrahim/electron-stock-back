<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['produit_id', 'variante_id', 'entrepot_id', 'quantite', 'seuil_alerte', 'cout_moyen_pondere'])]
class Stock extends Model
{
    use HasFactory;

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

    /**
     * Détermine si cette ligne de stock est sous le seuil d'alerte.
     * Priorité : seuil de la ligne > seuil du produit > seuil par défaut de la config entreprise.
     */
    public function estEnAlerte(): bool
    {
        $seuil = $this->seuil_alerte
            ?? $this->produit->seuil_alerte_stock
            ?? optional($this->produit->entreprise?->configuration)->seuil_alerte_stock_defaut;

        return $this->quantite <= (int) $seuil;
    }
}
