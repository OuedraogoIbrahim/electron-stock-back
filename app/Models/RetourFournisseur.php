<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

#[Fillable([
    'entreprise_id', 'reception_fournisseur_id', 'user_id', 'id_local', 'numero', 'date_avoir',
    'reference_avoir', 'motif', 'montant_ht', 'tva_montant', 'montant_ttc', 'montant_impute',
])]
class RetourFournisseur extends Model
{
    use BelongsToEntreprise;

    protected $table = 'retours_fournisseur';

    protected $appends = ['credit_disponible'];

    public function reception(): BelongsTo
    {
        return $this->belongsTo(ReceptionFournisseur::class, 'reception_fournisseur_id');
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(LigneRetourFournisseur::class);
    }

    public function utilisations(): HasMany
    {
        return $this->hasMany(UtilisationAvoirFournisseur::class, 'retour_fournisseur_id');
    }

    public function autresReceptionsDuFournisseur(): Builder
    {
        return ReceptionFournisseur::where('entreprise_id', $this->entreprise_id)
            ->where('fournisseur_id', $this->reception()->select('fournisseur_id')->getQuery())
            ->whereKeyNot($this->reception_fournisseur_id);
    }

    public function justificatif(): MorphOne
    {
        return $this->morphOne(DocumentJustificatif::class, 'entite_liee');
    }

    public function getCreditDisponibleAttribute(): float
    {
        $utilise = $this->relationLoaded('utilisations')
            ? $this->utilisations->sum('montant')
            : $this->utilisations()->sum('montant');

        return max(0, round((float) $this->montant_ttc - (float) $this->montant_impute - (float) $utilise, 2));
    }

    protected function casts(): array
    {
        return [
            'date_avoir' => 'immutable_date:Y-m-d',
            'montant_ht' => 'decimal:2',
            'tva_montant' => 'decimal:2',
            'montant_ttc' => 'decimal:2',
            'montant_impute' => 'decimal:2',
        ];
    }
}
