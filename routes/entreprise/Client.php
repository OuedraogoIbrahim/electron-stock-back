<?php

use App\Http\Controllers\Api\Entreprise\Client\ClientController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'licence.active'])->group(function () {
    Route::get('/entreprise/clients', [ClientController::class, 'index'])->middleware('permission:client.view');
    Route::post('/entreprise/clients', [ClientController::class, 'store'])->middleware('permission:client.manage');
    Route::get('/entreprise/clients/{id}', [ClientController::class, 'show'])->middleware('permission:client.view');
    Route::put('/entreprise/clients/{id}', [ClientController::class, 'update'])->middleware('permission:client.manage');
    Route::delete('/entreprise/clients/{id}', [ClientController::class, 'destroy'])->middleware('permission:client.manage');
});
