<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'entreprise_id', 'id_local', 'nom', 'telephone', 'email', 'adresse', 'limite_credit', 'actif',
])]
class Client extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected function casts(): array
    {
        return [
            'limite_credit' => 'decimal:2',
            // 'actif'         => 'boolean',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function ventes(): HasMany
    {
        return $this->hasMany(Vente::class);
    }

    /** Somme des montants restants dus (ventes impayées ou partielles). */
    public function getCreanceActuelleAttribute(): float
    {
        return (float) $this->ventes()
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereIn('statut_paiement', ['impayee', 'partielle'])
            ->selectRaw('COALESCE(SUM(total - montant_paye), 0) as creance')
            ->value('creance');
    }
}
