<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['entreprise_id', 'compte_syscohada', 'libelle', 'debit', 'credit'])]
class SoldeOuverture extends Model
{
    use BelongsToEntreprise;

    protected $table = 'soldes_ouverture';

    protected function casts(): array
    {
        return ['debit' => 'decimal:2', 'credit' => 'decimal:2'];
    }
}
