<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Facture extends Model
{
    use BelongsToEntreprise, SoftDeletes;

    protected $fillable = [
        'entreprise_id',
        'id_local',
        'numero',
        'date_emission',
        'date_echeance',
        'statut',
        'client_comptant',
        'client_id',
        'vente_id',
        'sous_total',
        'remise_globale_type',
        'remise_globale_valeur',
        'total_ht',
        'tva',
        'total_ttc',
        'statut_paiement',
        'montant_paye',
        'notes',
        'conditions_paiement',
        'user_id',
    ];

    protected $casts = [
        'date_emission' => 'date',
        'date_echeance' => 'date',
        'client_comptant' => 'boolean',
        'sous_total' => 'decimal:2',
        'remise_globale_valeur' => 'decimal:2',
        'total_ht' => 'decimal:2',
        'tva' => 'decimal:2',
        'total_ttc' => 'decimal:2',
        'montant_paye' => 'decimal:2',
    ];

    public function entreprise()
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function vente()
    {
        return $this->belongsTo(Vente::class);
    }

    public function lignes()
    {
        return $this->hasMany(LigneFacture::class);
    }

    public function paiements()
    {
        return $this->hasMany(PaiementFacture::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
