<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LigneFacture extends Model
{
    protected $table = 'lignes_facture';

    protected $fillable = [
        'facture_id',
        'produit_id',
        'variante_id',
        'designation',
        'quantite',
        'prix_unitaire',
        'remise_type',
        'remise_valeur',
        'total_ligne',
    ];

    protected $casts = [
        'quantite' => 'integer',
        'prix_unitaire' => 'decimal:2',
        'remise_valeur' => 'decimal:2',
        'total_ligne' => 'decimal:2',
    ];

    public function facture()
    {
        return $this->belongsTo(Facture::class);
    }

    public function produit()
    {
        return $this->belongsTo(Produit::class);
    }
}
