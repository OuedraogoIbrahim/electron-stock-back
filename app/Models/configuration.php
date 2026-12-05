<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'entreprise_id',
    'mode_authentification_hors_ligne',
    'duree_tolerance_token_expire_heures',
    'devise_defaut',
    'format_date',
    'seuil_alerte_stock_defaut',
    'methode_valorisation_stock',
    'autoriser_stock_negatif',
    'seuil_alerte_ecart_inventaire_pourcentage',
    'sessions_caisse_obligatoires',
    'prefixe_numero_vente',
    'gestion_clients_activee',
    'tva_activee',
    'taux_tva_defaut',
])]
class Configuration extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected function casts(): array
    {
        return [
            'tva_activee'     => 'boolean',
            'taux_tva_defaut' => 'decimal:2',
        ];
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }
}