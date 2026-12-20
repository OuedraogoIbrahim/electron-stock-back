<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'entreprise_id', 'id_local', 'entrepot_id', 'user_id', 'statut',
    'montant_initial', 'montant_especes', 'montant_mobile_money', 'montant_carte',
    'montant_virement', 'montant_credit',
    'montant_final_theorique', 'montant_final_compte', 'ecart',
    'date_ouverture', 'date_fermeture',
])]
class SessionCaisse extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected $table = 'sessions_caisse';

    protected function casts(): array
    {
        return [
            'montant_initial'          => 'decimal:2',
            'montant_especes'          => 'decimal:2',
            'montant_mobile_money'     => 'decimal:2',
            'montant_carte'            => 'decimal:2',
            'montant_virement'         => 'decimal:2',
            'montant_credit'           => 'decimal:2',
            'montant_final_theorique'  => 'decimal:2',
            'montant_final_compte'     => 'decimal:2',
            'ecart'                    => 'decimal:2',
            'date_ouverture'           => 'datetime',
            'date_fermeture'           => 'datetime',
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ventes(): HasMany
    {
        return $this->hasMany(Vente::class);
    }
}
