<?php

use App\Http\Controllers\Api\Entreprise\Facturation\FactureController;
use App\Http\Controllers\Api\Entreprise\Facturation\FacturePdfController;
use App\Http\Controllers\Api\Entreprise\Facturation\DevisController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    // Factures
    Route::post('/entreprise/factures', [FactureController::class, 'store'])->middleware('permission:facture.manage');
    Route::get('/entreprise/factures', [FactureController::class, 'index'])->middleware('permission:facture.view');
    Route::get('/entreprise/factures/{id}', [FactureController::class, 'show'])->middleware('permission:facture.view');
    Route::put('/entreprise/factures/{id}', [FactureController::class, 'update'])->middleware('permission:facture.manage');
    Route::delete('/entreprise/factures/{id}', [FactureController::class, 'destroy'])->middleware('permission:facture.manage');
    Route::get('/entreprise/factures/numero/suivant', [FactureController::class, 'getNextNumero'])->middleware('permission:facture.view');
    Route::get('/entreprise/factures/vente/{venteId}', [FactureController::class, 'getByVenteId'])->middleware('permission:facture.view');
    Route::get('/entreprise/factures/client/{clientId}', [FactureController::class, 'getByClientId'])->middleware('permission:facture.view');
    Route::post('/entreprise/factures/{id}/lignes', [FactureController::class, 'storeLigne'])->middleware('permission:facture.manage');
    Route::get('/entreprise/factures/{id}/lignes', [FactureController::class, 'getLignes'])->middleware('permission:facture.view');
    Route::post('/entreprise/factures/{id}/paiements', [FactureController::class, 'storePaiement'])->middleware('permission:facture.manage');
    Route::get('/entreprise/factures/{facture}/pdf', [FacturePdfController::class, 'generate'])->middleware('permission:facture.view');

    // Devis
    Route::post('/entreprise/devis', [DevisController::class, 'store'])->middleware('permission:devis.manage');
    Route::get('/entreprise/devis', [DevisController::class, 'index'])->middleware('permission:devis.view');
    Route::get('/entreprise/devis/{id}', [DevisController::class, 'show'])->middleware('permission:devis.view');
    Route::put('/entreprise/devis/{id}', [DevisController::class, 'update'])->middleware('permission:devis.manage');
    Route::delete('/entreprise/devis/{id}', [DevisController::class, 'destroy'])->middleware('permission:devis.manage');
    Route::get('/entreprise/devis/numero/suivant', [DevisController::class, 'getNextNumero'])->middleware('permission:devis.view');
    Route::get('/entreprise/devis/client/{clientId}', [DevisController::class, 'getByClientId'])->middleware('permission:devis.view');
    Route::get('/entreprise/devis/facture/{factureId}', [DevisController::class, 'getByFactureId'])->middleware('permission:devis.view');
    Route::get('/entreprise/devis/expires', [DevisController::class, 'getExpires'])->middleware('permission:devis.view');
    Route::post('/entreprise/devis/{id}/convertir-facture', [DevisController::class, 'convertirEnFacture'])->middleware('permission:devis.manage');
    Route::post('/entreprise/devis/{id}/marquer-expire', [DevisController::class, 'marquerCommeExpire'])->middleware('permission:devis.manage');
    Route::post('/entreprise/devis/{id}/lignes', [DevisController::class, 'storeLigne'])->middleware('permission:devis.manage');
    Route::get('/entreprise/devis/{id}/lignes', [DevisController::class, 'getLignes'])->middleware('permission:devis.view');
});
