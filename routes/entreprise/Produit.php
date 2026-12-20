<?php

use App\Http\Controllers\Api\Entreprise\Produit\CategorieProduitController;
use App\Http\Controllers\Api\Entreprise\Produit\ProduitController;
use App\Http\Controllers\Api\Entreprise\Produit\StockController;
use App\Http\Controllers\Api\Entreprise\Produit\VarianteProduitController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'licence.active'])->group(function () {
    // CatÃƒÂ©gories Ã¢â‚¬â€ Lecture : produit.view, Actions : produit.manage
    Route::get('/entreprise/categories-produits',       [CategorieProduitController::class, 'index'])->middleware('permission:produit.view');
    Route::get('/entreprise/categories-produits/{id}',  [CategorieProduitController::class, 'show'])->middleware('permission:produit.view');
    Route::post('/entreprise/categories-produits',      [CategorieProduitController::class, 'store'])->middleware('permission:produit.manage');
    Route::put('/entreprise/categories-produits/{id}',  [CategorieProduitController::class, 'update'])->middleware('permission:produit.manage');
    Route::delete('/entreprise/categories-produits/{id}', [CategorieProduitController::class, 'destroy'])->middleware('permission:produit.manage');

    // Produits Ã¢â‚¬â€ Lecture : produit.view, Actions granulaires
    Route::get('/entreprise/produits',            [ProduitController::class, 'index'])->middleware('permission:produit.view');
    Route::get('/entreprise/produits/sync',       [ProduitController::class, 'sync'])->middleware('permission:produit.view');
    Route::get('/entreprise/produits/{id}',       [ProduitController::class, 'show'])->middleware('permission:produit.view');
    Route::post('/entreprise/produits',           [ProduitController::class, 'store'])->middleware('permission:produit.create');
    Route::put('/entreprise/produits/{id}',       [ProduitController::class, 'update'])->middleware('permission:produit.update');
    Route::delete('/entreprise/produits/{id}',    [ProduitController::class, 'destroy'])->middleware('permission:produit.delete');
    Route::post('/entreprise/produits/{id}/photo', [ProduitController::class, 'uploadPhoto'])->middleware('permission:produit.update');

    // Variantes Ã¢â‚¬â€ Lecture : produit.view, Actions : produit.manage
    Route::get('/entreprise/variantes-produits',                    [VarianteProduitController::class, 'allVariantes'])->middleware('permission:produit.view');
    Route::get('/entreprise/produits/{produit_id}/variantes',       [VarianteProduitController::class, 'index'])->middleware('permission:produit.view');
    Route::post('/entreprise/produits/{produit_id}/variantes',      [VarianteProduitController::class, 'store'])->middleware('permission:produit.manage');
    Route::put('/entreprise/produits/{produit_id}/variantes/{id}',  [VarianteProduitController::class, 'update'])->middleware('permission:produit.manage');
    Route::delete('/entreprise/produits/{produit_id}/variantes/{id}', [VarianteProduitController::class, 'destroy'])->middleware('permission:produit.manage');

    // Stocks Ã¢â‚¬â€ stock.view
    Route::get('/entreprise/stocks', [StockController::class, 'index'])->middleware('permission:stock.view');
});
