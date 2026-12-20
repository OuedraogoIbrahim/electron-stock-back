<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Entreprise\EntrepriseController;

Route::prefix('entreprise')->middleware(['auth:sanctum', 'licence.active', 'permission:entreprise.manage'])->group(function () {
    Route::get('/infos', [EntrepriseController::class, 'index']);
    Route::put('/infos', [EntrepriseController::class, 'update']);
    Route::post('/logo', [EntrepriseController::class, 'updateLogo']);
    Route::delete('/logo', [EntrepriseController::class, 'deleteLogo']);
});
