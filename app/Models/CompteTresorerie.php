<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'entreprise_id',
    'id_local',
    'libelle',
    'type',
    'numero_compte',
    'solde_initial',
    'devise',
    'est_defaut',
    'actif',
])]
class CompteTresorerie extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected $table = 'comptes_tresorerie';

    protected function casts(): array
    {
        return [
            'solde_initial' => 'decimal:2',
            'est_defaut'    => 'boolean',
            'actif'         => 'boolean',
        ];
    }

    public const COMPTES_DEFAUT = [
        [
            'libelle'    => 'Caisse principale',
            'type'       => 'caisse',
            'est_defaut' => true,
        ],
        [
            'libelle'    => 'Compte bancaire principal',
            'type'       => 'banque',
            'est_defaut' => true,
        ],
        [
            'libelle'    => 'Portefeuille Mobile Money',
            'type'       => 'mobile_money',
            'est_defaut' => true,
        ],
    ];

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function mouvements(): HasMany
    {
        return $this->hasMany(MouvementTresorerie::class, 'compte_tresorerie_id');
    }

    /**
     * Crée les trois comptes de trésorerie par défaut (Caisse, Banque, Mobile Money)
     * pour une entreprise lors de son initialisation.
     */
    public static function creerComptesParDefaut(int $entrepriseId, string $devise = 'XOF'): void
    {
        foreach (self::COMPTES_DEFAUT as $compte) {
            static::firstOrCreate(
                [
                    'entreprise_id' => $entrepriseId,
                    'type'          => $compte['type'],
                    'est_defaut'    => true,
                ],
                [
                    'libelle'       => $compte['libelle'],
                    'solde_initial' => 0,
                    'devise'        => $devise,
                    'actif'         => true,
                ]
            );
        }
    }
}
