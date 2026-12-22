<?php

use App\Http\Controllers\Api\Entreprise\Licence\LicenceController;
use App\Http\Controllers\Api\Entreprise\Licence\PlanController;
use Illuminate\Support\Facades\Route;

// Tarifs et durée d'essai publics (utilisés par l'écran d'inscription).
Route::get('/entreprise/plans-publics', [PlanController::class, 'publics']);

// Accessible même avec une licence expirée/révoquée : permet à l'application
// d'afficher l'écran de blocage et de tenter une vérification.
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/entreprise/licence', [LicenceController::class, 'show']);
    Route::post('/entreprise/licence/verifier', [LicenceController::class, 'verifier']);
    Route::get('/entreprise/plans', [PlanController::class, 'index']);
});
