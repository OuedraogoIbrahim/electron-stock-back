<?php

use App\Http\Controllers\Api\Entreprise\Sync\SyncController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/entreprise/sync-status', [SyncController::class, 'status']);
});
