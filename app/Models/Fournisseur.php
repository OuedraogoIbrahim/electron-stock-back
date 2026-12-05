<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'entreprise_id', 'id_local', 'nom', 'telephone', 'email', 'adresse', 'actif',
])]
class Fournisseur extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected function casts(): array
    {
        return [
            // 'actif' => 'boolean',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function receptions(): HasMany
    {
        return $this->hasMany(ReceptionFournisseur::class);
    }

    /** Somme des dettes restantes (réceptions impayées ou partielles). */
    public function getDetteTotaleAttribute(): float
    {
        return (float) $this->receptions()
            ->whereIn('statut_paiement', ['impayee', 'partielle'])
            ->selectRaw('COALESCE(SUM('.ReceptionFournisseur::SOLDE_RESTANT_SQL.'), 0) as dette')
            ->value('dette');
    }
}
