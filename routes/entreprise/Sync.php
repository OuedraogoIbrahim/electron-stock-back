<?php

use App\Http\Controllers\Api\Entreprise\Sync\SyncController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'licence.active'])->group(function () {
    Route::get('/entreprise/sync-status', [SyncController::class, 'status']);
    Route::get('/entreprise/export-complet', [SyncController::class, 'exportComplet']);
    Route::post('/entreprise/sync/fournisseurs', [SyncController::class, 'syncFournisseurs']);
    Route::post('/entreprise/sync/receptions-fournisseur', [SyncController::class, 'syncReceptionsFournisseur']);
    Route::post('/entreprise/sync/paiements-dette-fournisseur', [SyncController::class, 'syncPaiementsDetteFournisseur']);
});
