<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'entreprise_id',
    'id_local',
    'numero',
    'periode_debut',
    'periode_fin',
    'chiffre_affaires_ht',
    'tva_collectee',
    'tva_deductible_achats',
    'tva_deductible_depenses',
    'tva_deductible_totale',
    'credit_tva_anterieur',
    'tva_nette_a_payer',
    'credit_tva_a_reporter',
    'statut',
    'date_declaration',
    'date_paiement',
    'mode_paiement',
    'compte_tresorerie_id',
    'notes',
    'user_id',
])]
class DeclarationTva extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected $table = 'declarations_tva';

    protected function casts(): array
    {
        return [
            'periode_debut'           => 'date:Y-m-d',
            'periode_fin'             => 'date:Y-m-d',
            'date_declaration'        => 'date:Y-m-d',
            'date_paiement'           => 'date:Y-m-d',
            'chiffre_affaires_ht'     => 'decimal:2',
            'tva_collectee'           => 'decimal:2',
            'tva_deductible_achats'   => 'decimal:2',
            'tva_deductible_depenses' => 'decimal:2',
            'tva_deductible_totale'   => 'decimal:2',
            'credit_tva_anterieur'    => 'decimal:2',
            'tva_nette_a_payer'       => 'decimal:2',
            'credit_tva_a_reporter'   => 'decimal:2',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function compteTresorerie(): BelongsTo
    {
        return $this->belongsTo(CompteTresorerie::class, 'compte_tresorerie_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
