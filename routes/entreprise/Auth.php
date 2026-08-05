<?php

use App\Http\Controllers\Api\Entreprise\Auth\AuthController;
use Illuminate\Support\Facades\Route;

// Routes publiques — pas besoin d'être authentifié
Route::post('/entreprise/register', [AuthController::class, 'register']);
Route::post('/entreprise/login',    [AuthController::class, 'login']);

// Routes protégées par Sanctum
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/entreprise/logout',          [AuthController::class, 'logout']);
    Route::post('/entreprise/refresh',         [AuthController::class, 'refresh']);
    Route::get('/entreprise/me',               [AuthController::class, 'me']);
    Route::post('/entreprise/change-password', [AuthController::class, 'changePassword']);
});