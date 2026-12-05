<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'entreprise_id', 'id_local', 'entrepot_id', 'client_id', 'session_caisse_id', 'numero',
    'type', 'vente_origine_id', 'statut',
    'sous_total', 'remise_globale_type', 'remise_globale_valeur', 'total_ht', 'tva_montant', 'total',
    'statut_paiement', 'montant_paye', 'user_id', 'created_at',
])]
class Vente extends Model
{
    use BelongsToEntreprise, HasFactory;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'sous_total'              => 'decimal:2',
            'remise_globale_valeur'   => 'decimal:2',
            'total_ht'                => 'decimal:2',
            'tva_montant'             => 'decimal:2',
            'total'                   => 'decimal:2',
            'montant_paye'            => 'decimal:2',
            'created_at'              => 'datetime',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function entrepot(): BelongsTo
    {
        return $this->belongsTo(Entrepot::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function sessionCaisse(): BelongsTo
    {
        return $this->belongsTo(SessionCaisse::class);
    }

    public function venteOrigine(): BelongsTo
    {
        return $this->belongsTo(self::class, 'vente_origine_id');
    }

    public function avoirs(): HasMany
    {
        return $this->hasMany(self::class, 'vente_origine_id');
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(LigneVente::class);
    }

    public function paiements(): HasMany
    {
        return $this->hasMany(PaiementVente::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
