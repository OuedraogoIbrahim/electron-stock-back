<?php

use App\Http\Controllers\Api\Entreprise\Fournisseur\FournisseurController;
use App\Http\Controllers\Api\Entreprise\Fournisseur\ReceptionFournisseurController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    // Fournisseurs
    Route::get('/entreprise/fournisseurs', [FournisseurController::class, 'index'])->middleware('permission:fournisseur.view');
    Route::post('/entreprise/fournisseurs', [FournisseurController::class, 'store'])->middleware('permission:fournisseur.manage');
    Route::get('/entreprise/fournisseurs/{id}', [FournisseurController::class, 'show'])->middleware('permission:fournisseur.view');
    Route::put('/entreprise/fournisseurs/{id}', [FournisseurController::class, 'update'])->middleware('permission:fournisseur.manage');
    Route::delete('/entreprise/fournisseurs/{id}', [FournisseurController::class, 'destroy'])->middleware('permission:fournisseur.manage');

    // Réceptions fournisseurs
    Route::get('/entreprise/receptions-fournisseur', [ReceptionFournisseurController::class, 'index'])->middleware('permission:reception.view');
    Route::get('/entreprise/receptions-fournisseur/sync', [ReceptionFournisseurController::class, 'sync'])->middleware('permission:reception.view');
    Route::post('/entreprise/receptions-fournisseur', [ReceptionFournisseurController::class, 'store'])->middleware('permission:reception.create');
    Route::get('/entreprise/receptions-fournisseur/{id}', [ReceptionFournisseurController::class, 'show'])->middleware('permission:reception.view');
    Route::post('/entreprise/receptions-fournisseur/{id}/paiements', [ReceptionFournisseurController::class, 'ajouterPaiement'])->middleware('permission:reception.paiement');
});
