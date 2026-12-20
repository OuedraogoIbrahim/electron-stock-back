<?php

use App\Http\Controllers\Api\SuperAdmin\AuthSuperAdminController;
use App\Http\Controllers\Api\SuperAdmin\LicenceAdminController;
use Illuminate\Support\Facades\Route;

Route::prefix('superadmin')->group(function () {
    Route::post('/login', [AuthSuperAdminController::class, 'login']);

    Route::middleware(['auth:superadmin', 'superadmin.only'])->group(function () {
        Route::post('/logout', [AuthSuperAdminController::class, 'logout']);
        Route::get('/me', [AuthSuperAdminController::class, 'me']);

        Route::get('/entreprises', [LicenceAdminController::class, 'entreprises']);
        Route::get('/entreprises/{entreprise}/licence', [LicenceAdminController::class, 'show']);
        Route::post('/entreprises/{entreprise}/licence', [LicenceAdminController::class, 'definir']);
        Route::delete('/entreprises/{entreprise}/licence', [LicenceAdminController::class, 'revoquer']);
    });
});
