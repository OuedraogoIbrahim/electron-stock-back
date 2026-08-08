<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaiementFacture extends Model
{
    protected $table = "paiements_facture";
    protected $fillable = [
        'facture_id',
        'mode_paiement',
        'montant',
        'reference',
        'notes',
        'user_id',
    ];

    protected $casts = [
        'montant' => 'decimal:2',
    ];

    public function facture()
    {
        return $this->belongsTo(Facture::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
