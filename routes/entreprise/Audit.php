<?php

use App\Http\Controllers\Api\Entreprise\Audit\AuditController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'permission:audit.view'])->group(function () {
    Route::get('/entreprise/audit', [AuditController::class, 'index']);
});
