<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Entreprise\Dashboard\DashboardController;

Route::prefix('entreprise/dashboard')->middleware(['auth:sanctum', 'licence.active'])->group(function () {
    Route::get('/stats', [DashboardController::class, 'stats']);
    Route::get('/evolution-ventes', [DashboardController::class, 'evolutionVentes']);
    Route::get('/top-produits', [DashboardController::class, 'topProduits']);
    Route::get('/repartition-paiements', [DashboardController::class, 'repartitionPaiements']);
    Route::get('/activite-recente', [DashboardController::class, 'activiteRecente']);
    Route::get('/top-clients', [DashboardController::class, 'topClients']);
    Route::get('/evolution-stock', [DashboardController::class, 'evolutionStock']);
    Route::get('/repartition-categories', [DashboardController::class, 'repartitionCategories']);
});
