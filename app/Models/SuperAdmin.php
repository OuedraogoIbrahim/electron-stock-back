<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Compte d'administration de la plateforme : voient toutes les entreprises et
 * gèrent leurs licences. Différent des `User` rattachés à une entreprise.
 */
#[Fillable([
    'nom',
    'email',
    'password',
    'actif',
    'dernier_login_at',
    'dernier_login_ip',
])]
#[Hidden(['password', 'remember_token'])]
class SuperAdmin extends Authenticatable
{
    use HasApiTokens;

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'actif' => 'boolean',
            'dernier_login_at' => 'datetime',
        ];
    }
}
