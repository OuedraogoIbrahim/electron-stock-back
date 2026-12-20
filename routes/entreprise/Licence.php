<?php

use App\Http\Controllers\Api\Entreprise\Licence\LicenceController;
use Illuminate\Support\Facades\Route;

// Accessible même avec une licence expirée/révoquée : permet à l'application
// d'afficher l'écran de blocage et de tenter une vérification.
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/entreprise/licence', [LicenceController::class, 'show']);
    Route::post('/entreprise/licence/verifier', [LicenceController::class, 'verifier']);
});
