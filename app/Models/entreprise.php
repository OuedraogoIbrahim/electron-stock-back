<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['nom', 'logo', 'adresse', 'telephone', 'email', 'actif', 'ifu', 'rccm', 'regime_fiscal', 'mobile_money', 'nom_banque', 'iban', 'rib'])]
class Entreprise extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            // 'actif' => 'boolean',
        ];
    }

    public function configuration(): HasOne
    {
        return $this->hasOne(Configuration::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function roles(): HasMany
    {
        return $this->hasMany(Role::class);
    }
}