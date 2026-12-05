<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ligne de réception fournisseur (B7).
 *
 * Pas de trait `BelongsToEntreprise` : la table ne porte pas d'`entreprise_id`,
 * elle est cloisonnée par sa réception parente — même parti que `LigneVente`,
 * `LigneFacture` et `LigneDevis`.
 */
#[Fillable([
    'reception_fournisseur_id', 'produit_id', 'variante_id', 'quantite',
    'prix_achat_unitaire', 'created_at',
])]
class LigneReceptionFournisseur extends Model
{
    use HasFactory;

    protected $table = 'lignes_reception_fournisseur';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'quantite'            => 'integer',
            'prix_achat_unitaire' => 'decimal:2',
            'created_at'          => 'datetime',
        ];
    }

    public function reception(): BelongsTo
    {
        return $this->belongsTo(ReceptionFournisseur::class, 'reception_fournisseur_id');
    }

    public function produit(): BelongsTo
    {
        return $this->belongsTo(Produit::class);
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(VarianteProduit::class, 'variante_id');
    }

    public function lignesRetour(): HasMany
    {
        return $this->hasMany(LigneRetourFournisseur::class, 'ligne_reception_fournisseur_id');
    }
}
