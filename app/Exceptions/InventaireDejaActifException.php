<?php

namespace App\Exceptions;

use App\Models\Inventaire;
use RuntimeException;

/**
 * Lancée quand on tente d'ouvrir un inventaire sur un entrepôt
 * qui en a déjà un en cours ou terminé.
 */
class InventaireDejaActifException extends RuntimeException
{
    public function __construct(public readonly Inventaire $inventaireExistant)
    {
        parent::__construct(
            "Un inventaire est déjà actif sur cet entrepôt (ID : {$inventaireExistant->id}, statut : {$inventaireExistant->statut})."
        );
    }
}
