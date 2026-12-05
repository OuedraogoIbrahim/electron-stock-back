<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'entreprise_id', 'id_local', 'produit_id', 'variante_id', 'entrepot_id', 'entrepot_destination_id',
    'type', 'quantite', 'sens', 'prix_achat_unitaire', 'cout_moyen_pondere_apres', 'etat_stock_avant',
    'motif', 'source_type', 'source_id', 'user_id',
])]
class MouvementStock extends Model
{
    use BelongsToEntreprise, HasFactory;

    // Eloquent pluraliserait en "mouvement_stocks" — on force le bon nom.
    protected $table = 'mouvements_stock';

    protected $hidden = ['etat_stock_avant'];

    // Uniquement created_at, géré automatiquement par useCurrent() en migration.
    // Un mouvement n'est jamais modifié après création — seulement compensé par un mouvement inverse.
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'quantite' => 'integer',
            'prix_achat_unitaire' => 'decimal:2',
            'cout_moyen_pondere_apres' => 'decimal:2',
            'etat_stock_avant' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public static function deltaQuantite(string $type, int $quantite, ?string $sens): int
    {
        return match ($type) {
            'entree' => $quantite,
            'sortie', 'transfert' => -$quantite,
            'ajustement' => $sens === 'negatif' ? -$quantite : $quantite,
        };
    }

    public function produit(): BelongsTo
    {
        return $this->belongsTo(Produit::class);
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(VarianteProduit::class, 'variante_id');
    }

    public function entrepot(): BelongsTo
    {
        return $this->belongsTo(Entrepot::class);
    }

    public function entrepotDestination(): BelongsTo
    {
        return $this->belongsTo(Entrepot::class, 'entrepot_destination_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
