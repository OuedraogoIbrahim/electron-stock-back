<?php

use App\Http\Controllers\Api\Entreprise\MouvementStock\MouvementStockController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    // Enregistrer un mouvement (entrée, sortie, transfert, ajustement)
    Route::post('/entreprise/mouvements-stock', [MouvementStockController::class, 'store'])->middleware('permission:stock.create');

    // Historique paginé (filtres : produit_id, entrepot_id, type, date_debut, date_fin, user_id)
    Route::get('/entreprise/mouvements-stock', [MouvementStockController::class, 'index'])->middleware('permission:stock.view');

    // Synchronisation complète (sans pagination)
    Route::get('/entreprise/mouvements-stock/sync', [MouvementStockController::class, 'sync'])->middleware('permission:stock.view');

    // Détail d'un mouvement
    Route::get('/entreprise/mouvements-stock/{id}', [MouvementStockController::class, 'show'])->middleware('permission:stock.view');
});
