<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;

#[Fillable([
    'entreprise_id',
    'id_local',
    'numero',
    'date_depense',
    'categorie_depense_id',
    'fournisseur_id',
    'libelle',
    'montant_ht',
    'tva_montant',
    'montant_ttc',
    'mode_paiement',
    'statut',
    'notes',
    'user_id',
])]
class Depense extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected $table = 'depenses';

    protected function casts(): array
    {
        return [
            'date_depense' => 'date:Y-m-d',
            'montant_ht'   => 'decimal:2',
            'tva_montant'  => 'decimal:2',
            'montant_ttc'  => 'decimal:2',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function categorie(): BelongsTo
    {
        return $this->belongsTo(CategorieDepense::class, 'categorie_depense_id');
    }

    public function justificatif(): MorphOne
    {
        return $this->morphOne(DocumentJustificatif::class, 'entite_liee');
    }

    public function fournisseur(): BelongsTo
    {
        return $this->belongsTo(Fournisseur::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
