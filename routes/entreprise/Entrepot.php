<?php

use App\Http\Controllers\Api\Entreprise\Entrepot\EntrepotController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'licence.active'])->group(function () {
    // Lecture : entrepot.view
    Route::get('/entreprise/entrepots',       [EntrepotController::class, 'index'])->middleware('permission:entrepot.view');
    Route::get('/entreprise/entrepots/{id}',  [EntrepotController::class, 'show'])->middleware('permission:entrepot.view');

    // Actions : entrepot.manage
    Route::post('/entreprise/entrepots',      [EntrepotController::class, 'store'])->middleware('permission:entrepot.manage');
    Route::put('/entreprise/entrepots/{id}',  [EntrepotController::class, 'update'])->middleware('permission:entrepot.manage');
    Route::delete('/entreprise/entrepots/{id}', [EntrepotController::class, 'destroy'])->middleware('permission:entrepot.manage');
});
