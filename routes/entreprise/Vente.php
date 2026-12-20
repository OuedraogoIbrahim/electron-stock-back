<?php

use App\Http\Controllers\Api\Entreprise\Vente\VenteController;
use App\Http\Controllers\Api\Entreprise\Vente\VentePdfController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'licence.active'])->group(function () {
    Route::post('/entreprise/ventes', [VenteController::class, 'store'])->middleware('permission:vente.create');
    Route::get('/entreprise/ventes', [VenteController::class, 'index'])->middleware('permission:vente.view');
    Route::get('/entreprise/ventes/sync', [VenteController::class, 'sync'])->middleware('permission:vente.view');
    Route::get('/entreprise/ventes/{id}', [VenteController::class, 'show'])->middleware('permission:vente.view');
    Route::post('/entreprise/ventes/{id}/paiements', [VenteController::class, 'ajouterPaiement'])->middleware('permission:vente.create');
    Route::post('/entreprise/ventes/{id}/avoir', [VenteController::class, 'creerAvoir'])->middleware('permission:vente.annuler');
    Route::get('/entreprise/ventes/{id}/recu', [VenteController::class, 'recu'])->middleware('permission:vente.view');
    Route::get('/entreprise/ventes/{id}/ticket', [VentePdfController::class, 'generate'])->middleware('permission:vente.view');
});
