<?php

use App\Http\Controllers\Api\Entreprise\Inventaire\InventaireController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    // Lecture : inventaire.view
    Route::get('/entreprise/inventaires', [InventaireController::class, 'index'])->middleware('permission:inventaire.view');
    Route::get('/entreprise/inventaires/{id}', [InventaireController::class, 'show'])->middleware('permission:inventaire.view');

    // Création : inventaire.create
    Route::post('/entreprise/inventaires', [InventaireController::class, 'store'])->middleware('permission:inventaire.create');
    Route::put('/entreprise/inventaires/{id}/lignes/{ligne}', [InventaireController::class, 'updateLigne'])->middleware('permission:inventaire.create');

    // Validation/Clôture : inventaire.valider
    Route::post('/entreprise/inventaires/{id}/terminer', [InventaireController::class, 'terminer'])->middleware('permission:inventaire.valider');
    Route::post('/entreprise/inventaires/{id}/valider', [InventaireController::class, 'valider'])->middleware('permission:inventaire.valider');
    Route::post('/entreprise/inventaires/{id}/annuler', [InventaireController::class, 'annuler'])->middleware('permission:inventaire.valider');
});
