<?php

use App\Http\Controllers\Api\Entreprise\Configuration\ConfigurationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'licence.active', 'permission:configuration.manage'])->group(function () {
    Route::get('/entreprise/configuration', [ConfigurationController::class, 'index']);
    Route::put('/entreprise/configuration', [ConfigurationController::class, 'update']);
});
