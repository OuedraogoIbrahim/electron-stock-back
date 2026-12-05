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
    'nom',
    'code_syscohada',
    'description',
    'est_systeme',
    'actif',
])]
class CategorieDepense extends Model
{
    use BelongsToEntreprise, HasFactory;

    protected $table = 'categories_depense';

    protected function casts(): array
    {
        return [
            'est_systeme' => 'boolean',
            'actif'       => 'boolean',
        ];
    }

    public const CATEGORIES_DEFAUT = [
        ['nom' => 'Loyers et charges locatives',     'code_syscohada' => '622', 'description' => 'Loyer boutique, entrepôt, magasin'],
        ['nom' => 'Salaires et charges sociales',    'code_syscohada' => '661', 'description' => 'Rémunérations du personnel et cotisations'],
        ['nom' => 'Eau, électricité et télécoms',    'code_syscohada' => '605', 'description' => 'SONABEL, ONEA, internet, téléphone'],
        ['nom' => 'Transport et déplacements',       'code_syscohada' => '618', 'description' => 'Livraisons, carburant, frais de déplacement'],
        ['nom' => 'Entretien et réparations',        'code_syscohada' => '624', 'description' => 'Maintenance matériel, locaux et véhicules'],
        ['nom' => 'Fournitures de bureau',           'code_syscohada' => '604', 'description' => 'Papeterie, emballages, consommables'],
        ['nom' => 'Publicité et marketing',          'code_syscohada' => '627', 'description' => 'Communication, enseignes, promotions'],
        ['nom' => 'Frais bancaires et Mobile Money', 'code_syscohada' => '631', 'description' => 'Frais de tenue de compte et commissions'],
        ['nom' => 'Impôts et taxes',                 'code_syscohada' => '641', 'description' => 'Patente, taxes locales, droits d\'enregistrement'],
        ['nom' => 'Autres charges d\'exploitation',  'code_syscohada' => '658', 'description' => 'Divers frais généraux courants'],
    ];

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function depenses(): HasMany
    {
        return $this->hasMany(Depense::class, 'categorie_depense_id');
    }

    /**
     * Crée les catégories de dépenses SYSCOHADA par défaut pour une entreprise.
     */
    public static function creerCategoriesParDefaut(int $entrepriseId): void
    {
        foreach (self::CATEGORIES_DEFAUT as $cat) {
            static::firstOrCreate(
                [
                    'entreprise_id' => $entrepriseId,
                    'nom'           => $cat['nom'],
                ],
                [
                    'code_syscohada' => $cat['code_syscohada'],
                    'description'    => $cat['description'],
                    'est_systeme'    => true,
                    'actif'          => true,
                ]
            );
        }
    }
}
