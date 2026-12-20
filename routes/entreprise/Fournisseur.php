<?php

use App\Http\Controllers\Api\Entreprise\Finance\DocumentJustificatifController;
use App\Http\Controllers\Api\Entreprise\Fournisseur\FournisseurController;
use App\Http\Controllers\Api\Entreprise\Fournisseur\ReceptionFournisseurController;
use App\Http\Controllers\Api\Entreprise\Fournisseur\RetourFournisseurController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'licence.active'])->group(function () {
    // Fournisseurs
    Route::get('/entreprise/fournisseurs', [FournisseurController::class, 'index'])->middleware('permission:fournisseur.view');
    Route::post('/entreprise/fournisseurs', [FournisseurController::class, 'store'])->middleware('permission:fournisseur.manage');
    Route::get('/entreprise/fournisseurs/{id}', [FournisseurController::class, 'show'])->middleware('permission:fournisseur.view');
    Route::put('/entreprise/fournisseurs/{id}', [FournisseurController::class, 'update'])->middleware('permission:fournisseur.manage');
    Route::delete('/entreprise/fournisseurs/{id}', [FournisseurController::class, 'destroy'])->middleware('permission:fournisseur.manage');

    // RÃƒÂ©ceptions fournisseurs
    Route::get('/entreprise/receptions-fournisseur', [ReceptionFournisseurController::class, 'index'])->middleware('permission:reception.view');
    Route::get('/entreprise/receptions-fournisseur/sync', [ReceptionFournisseurController::class, 'sync'])->middleware('permission:reception.view');
    Route::post('/entreprise/receptions-fournisseur', [ReceptionFournisseurController::class, 'store'])->middleware('permission:reception.create');
    Route::get('/entreprise/receptions-fournisseur/{id}', [ReceptionFournisseurController::class, 'show'])->middleware('permission:reception.view');
    Route::post('/entreprise/receptions-fournisseur/{id}/paiements', [ReceptionFournisseurController::class, 'ajouterPaiement'])->middleware('permission:reception.paiement');
    Route::post('/entreprise/receptions-fournisseur/{id}/retours', [RetourFournisseurController::class, 'store'])
        ->whereNumber('id')->middleware(['permission:reception.view', 'permission:reception.create']);

    Route::prefix('entreprise/retours-fournisseur/{id}')->where(['id' => '[0-9]+'])
        ->middleware(['permission:reception.view', 'permission:reception.paiement'])->controller(RetourFournisseurController::class)->group(function () {
            Route::get('/receptions-imputables', 'receptionsImputables');
            Route::get('/comptes-remboursement', 'comptesRemboursement');
            Route::post('/utilisations', 'utiliserCredit');
        });

    Route::prefix('entreprise/{typeJustificatif}/{id}/justificatif')
        ->where(['typeJustificatif' => 'receptions-fournisseur|retours-fournisseur', 'id' => '[0-9]+'])
        ->middleware('permission:reception.view')->controller(DocumentJustificatifController::class)->group(function () {
            Route::get('/', 'show');
            Route::get('/fichier', 'telecharger');
            Route::post('/', 'store')->middleware('permission:reception.create');
            Route::delete('/{documentId}', 'destroy')->whereNumber('documentId')->middleware('permission:reception.create');
        });
});
