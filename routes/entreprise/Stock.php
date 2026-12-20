<?php

use App\Http\Controllers\Api\Entreprise\Stock\LotController;
use App\Http\Controllers\Api\Entreprise\Stock\StockController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'licence.active'])->group(function () {
    // Liste des stocks (filtres : entrepot_id, en_alerte)
    Route::get('/entreprise/stocks', [StockController::class, 'index'])->middleware('permission:stock.view');

    // Fusion de lots (nÃƒÂ©cessite stock.lot.merge)
    Route::post('/entreprise/stock-lots/fusionner', [LotController::class, 'fusionner'])->middleware('permission:stock.lot.merge');
});
