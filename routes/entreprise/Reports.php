<?php

use App\Http\Controllers\Api\Entreprise\Reports\ReportsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'licence.active', 'permission:report.view'])->group(function () {
    Route::get('/entreprise/reports/ventes-journalieres', [ReportsController::class, 'ventesJournalieres']);
    Route::get('/entreprise/reports/ventes-periodiques', [ReportsController::class, 'ventesPeriodiques']);
    Route::get('/entreprise/reports/par-vendeur', [ReportsController::class, 'parVendeur']);
    Route::get('/entreprise/reports/par-produit', [ReportsController::class, 'parProduit']);
    Route::get('/entreprise/reports/par-client', [ReportsController::class, 'parClient']);
    Route::middleware('plan.feature:comptabilite')->group(function () {
        Route::get('/entreprise/reports/financier', [ReportsController::class, 'financier']);
        Route::get('/entreprise/reports/financier/export-pdf', [ReportsController::class, 'exportFinancierPdf']);
        Route::get('/entreprise/reports/financier/export-excel', [ReportsController::class, 'exportFinancierExcel']);
    });
});
