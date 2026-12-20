<?php

use App\Http\Controllers\Api\Entreprise\Caisse\SessionCaisseController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'licence.active'])->group(function () {
    Route::post('/entreprise/sessions-caisse', [SessionCaisseController::class, 'store'])->middleware('permission:caisse.manage');
    Route::get('/entreprise/sessions-caisse', [SessionCaisseController::class, 'index'])->middleware('permission:caisse.manage');
    Route::get('/entreprise/sessions-caisse/active', [SessionCaisseController::class, 'active'])->middleware('permission:caisse.manage');
    Route::post('/entreprise/sessions-caisse/{id}/fermer', [SessionCaisseController::class, 'fermer'])->middleware('permission:caisse.manage');
});
