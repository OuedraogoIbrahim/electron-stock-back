<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'entreprise_id', 'id_local', 'fournisseur_id', 'entrepot_id', 'reference_facture',
    'remise', 'montant_total', 'statut_paiement', 'montant_paye', 'user_id', 'created_at',
])]
class ReceptionFournisseur extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected $table = 'receptions_fournisseur';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'montant_total'   => 'decimal:2',
            'montant_paye'    => 'decimal:2',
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
