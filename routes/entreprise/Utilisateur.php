<?php

use App\Http\Controllers\Api\Entreprise\Utilisateur\UtilisateurController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'licence.active'])->group(function () {
    // Lecture : permission user.view
    Route::get('/entreprise/utilisateurs',       [UtilisateurController::class, 'index'])->middleware('permission:user.view');
    Route::get('/entreprise/utilisateurs/{id}',  [UtilisateurController::class, 'show'])->middleware('permission:user.view');

    // Actions : permission user.manage
    Route::post('/entreprise/utilisateurs',      [UtilisateurController::class, 'store'])->middleware('permission:user.manage');
    Route::put('/entreprise/utilisateurs/{id}',  [UtilisateurController::class, 'update'])->middleware('permission:user.manage');
    Route::delete('/entreprise/utilisateurs/{id}', [UtilisateurController::class, 'destroy'])->middleware('permission:user.manage');
});
