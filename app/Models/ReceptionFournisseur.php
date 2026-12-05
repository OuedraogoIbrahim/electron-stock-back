<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

#[Fillable([
    'entreprise_id', 'id_local', 'fournisseur_id', 'entrepot_id', 'reference_facture',
    'remise', 'total_ht', 'tva_montant', 'taux_tva_appliques', 'montant_total', 'statut_paiement', 'montant_paye', 'montant_avoirs_imputes', 'user_id', 'created_at',
])]
class ReceptionFournisseur extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected $table = 'receptions_fournisseur';

    public const SOLDE_RESTANT_SQL = 'CASE WHEN montant_total > montant_paye + montant_avoirs_imputes THEN montant_total - montant_paye - montant_avoirs_imputes ELSE 0 END';

    protected $appends = ['montant_restant'];

    protected function casts(): array
    {
        return [
            'total_ht'        => 'decimal:2',
            'tva_montant'     => 'decimal:2',
            'taux_tva_appliques' => 'array',
            'montant_total'   => 'decimal:2',
            'montant_paye'    => 'decimal:2',
            'montant_avoirs_imputes' => 'decimal:2',
            'created_at'      => 'datetime',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function fournisseur(): BelongsTo
    {
        return $this->belongsTo(Fournisseur::class);
    }

    public function entrepot(): BelongsTo
    {
        return $this->belongsTo(Entrepot::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function paiements(): HasMany
    {
        return $this->hasMany(PaiementDetteFournisseur::class, 'reception_fournisseur_id');
    }

    public function retours(): HasMany
    {
        return $this->hasMany(RetourFournisseur::class, 'reception_fournisseur_id');
    }

    public function imputationsAvoirs(): HasMany
    {
        return $this->hasMany(UtilisationAvoirFournisseur::class, 'reception_fournisseur_id');
    }

    public function justificatif(): MorphOne
    {
        return $this->morphOne(DocumentJustificatif::class, 'entite_liee');
    }

    public function getMontantRestantAttribute(): float
    {
        return max(0, round((float) $this->montant_total - (float) $this->montant_paye - (float) $this->montant_avoirs_imputes, 2));
    }

    public function mettreAJourReglement(array $attributs): void
    {
        $this->fill($attributs);
        $this->statut_paiement = match (true) {
            $this->montant_restant === 0.0 => 'payee',
            (float) $this->montant_paye > 0 || (float) $this->montant_avoirs_imputes > 0 => 'partielle',
            default => 'impayee',
        };
        $this->save();
    }

    /**
     * Détail des lignes réceptionnées (B7). Écrites dans la transaction de
     * `ReceptionFournisseurService::creer()`, en regard des mouvements de stock
     * qu'elles produisent — `mouvements()` reste la source de l'affichage du
     * détail, cette relation celle de l'export.
     */
    public function lignes(): HasMany
    {
        return $this->hasMany(LigneReceptionFournisseur::class, 'reception_fournisseur_id');
    }

    public function mouvements(): HasMany
    {
        return $this->hasMany(MouvementStock::class, 'source_id')
            ->where('source_type', 'reception_fournisseur');
    }
}
