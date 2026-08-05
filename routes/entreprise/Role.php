<?php

use App\Http\Controllers\Api\Entreprise\Role\PermissionController;
use App\Http\Controllers\Api\Entreprise\Role\RoleController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'permission:user.manage'])->group(function () {
    // Rôles
    Route::get('/entreprise/roles',       [RoleController::class, 'index']);
    Route::post('/entreprise/roles',      [RoleController::class, 'store']);
    Route::get('/entreprise/roles/{id}',  [RoleController::class, 'show']);
    Route::put('/entreprise/roles/{id}',  [RoleController::class, 'update']);
    Route::delete('/entreprise/roles/{id}', [RoleController::class, 'destroy']);

    // Permissions (lecture seule — pour l'UI de création de rôle)
    Route::get('/entreprise/permissions', [PermissionController::class, 'index']);
});
