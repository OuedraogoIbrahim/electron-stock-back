<?php

use App\Http\Controllers\Api\Entreprise\Role\PermissionController;
use App\Http\Controllers\Api\Entreprise\Role\RoleController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'licence.active', 'permission:user.manage'])->group(function () {
    // RÃ´les
    Route::get('/entreprise/roles',       [RoleController::class, 'index']);
    Route::post('/entreprise/roles',      [RoleController::class, 'store']);
    Route::get('/entreprise/roles/{id}',  [RoleController::class, 'show']);
    Route::put('/entreprise/roles/{id}',  [RoleController::class, 'update']);
    Route::delete('/entreprise/roles/{id}', [RoleController::class, 'destroy']);

    // Permissions (lecture seule â€” pour l'UI de crÃ©ation de rÃ´le)
    Route::get('/entreprise/permissions', [PermissionController::class, 'index']);
});
