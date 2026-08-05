<?php

namespace App\Exceptions;

use Exception;

class StockNegatifNonAutoriseException extends Exception
{
    public function __construct()
    {
        parent::__construct(
            'Ce mouvement entraînerait un stock négatif, ce qui n\'est pas autorisé pour cette entreprise.',
            422
        );
    }

    /**
     * Rendu HTTP de l'exception.
     */
    public function render(): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'error'   => 'stock_negatif_non_autorise',
        ], 422);
    }
}
