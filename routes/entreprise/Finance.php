<?php

use App\Http\Controllers\Api\Entreprise\Finance\CategorieDepenseController;
use App\Http\Controllers\Api\Entreprise\Finance\CompteTresorerieController;
use App\Http\Controllers\Api\Entreprise\Finance\DeclarationTvaController;
use App\Http\Controllers\Api\Entreprise\Finance\DepenseController;
use App\Http\Controllers\Api\Entreprise\Finance\DocumentJustificatifController;
use App\Http\Controllers\Api\Entreprise\Finance\ExerciceComptableController;
use App\Http\Controllers\Api\Entreprise\Finance\ImmobilisationController;
use App\Http\Controllers\Api\Entreprise\Finance\MouvementTresorerieController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'licence.active'])->prefix('entreprise')->group(function () {
    // Lecture légère des comptes pour le POS, la facturation et les ventes :
    // disponible sur tous les plans, sans exposer les soldes ni les mouvements.
    Route::get('/comptes-tresorerie/options', [CompteTresorerieController::class, 'options'])
        ->middleware('permission:tresorerie.view');

    // Trésorerie : incluse dans le plan Pro (et dans les plans supérieurs).
    Route::middleware('plan.feature:tresorerie')->group(function () {
        // Comptes de trésorerie (Caisse, Banque, Mobile Money)
        Route::get('/comptes-tresorerie/sync', [CompteTresorerieController::class, 'sync'])
            ->middleware('permission:tresorerie.view');
        Route::get('/comptes-tresorerie', [CompteTresorerieController::class, 'index'])
            ->middleware('permission:tresorerie.view');
        Route::post('/comptes-tresorerie', [CompteTresorerieController::class, 'store'])
            ->middleware('permission:tresorerie.manage');
        Route::put('/comptes-tresorerie/{id}', [CompteTresorerieController::class, 'update'])
            ->middleware('permission:tresorerie.manage');
        Route::delete('/comptes-tresorerie/{id}', [CompteTresorerieController::class, 'destroy'])
            ->middleware('permission:tresorerie.manage');

        // Mouvements de trésorerie & virements internes
        Route::get('/mouvements-tresorerie/sync', [MouvementTresorerieController::class, 'sync'])
            ->middleware('permission:tresorerie.view');
        Route::get('/mouvements-tresorerie', [MouvementTresorerieController::class, 'index'])
            ->middleware('permission:tresorerie.view');
        Route::post('/mouvements-tresorerie/virement', [MouvementTresorerieController::class, 'virement'])
            ->middleware('permission:tresorerie.manage');
        Route::post('/mouvements-tresorerie', [MouvementTresorerieController::class, 'store'])
            ->middleware('permission:tresorerie.manage');
        Route::delete('/mouvements-tresorerie/{id}', [MouvementTresorerieController::class, 'destroy'])
            ->middleware('permission:tresorerie.manage');
    });

    // Comptabilité, dépenses, TVA, immobilisations et exercices :
    // réservés au plan Business (et à l'essai).
    Route::middleware('plan.feature:comptabilite')->group(function () {
    Route::prefix('exercices-comptables')->controller(ExerciceComptableController::class)
        ->middleware('can:exercice.view')->group(function () {
            Route::get('/', 'index');
            Route::get('/{id}', 'show')->whereNumber('id');
            Route::get('/{id}/etats/{format}', 'exporter')->whereNumber('id')->whereIn('format', ['pdf', 'xlsx']);
            Route::middleware('can:exercice.manage')->group(function () {
                Route::post('/', 'store');
                Route::put('/{id}', 'update')->whereNumber('id');
                Route::post('/{id}/ouvrir', 'ouvrir')->whereNumber('id');
                Route::get('/{id}/cloture/mouvements', 'mouvementsOdisha')->whereNumber('id');
                Route::get('/{id}/cloture/stock-final', 'stockFinalOdisha')->whereNumber('id');
                Route::post('/{id}/cloture/importer-mouvements', 'importerMouvements')->whereNumber('id');
                Route::post('/{id}/cloture/apercu', 'apercuCloture')->whereNumber('id');
                Route::post('/{id}/cloture/apercu/etats/{format}', 'exporterApercu')->whereNumber('id')->whereIn('format', ['pdf', 'xlsx']);
                Route::post('/{id}/cloture', 'cloturer')->whereNumber('id');
                Route::delete('/{id}', 'destroy')->whereNumber('id');
            });
        });

    Route::prefix('immobilisations')->controller(ImmobilisationController::class)->group(function () {
        Route::middleware('can:immobilisation.view')->group(function () {
            Route::get('/', 'index');
            Route::get('/sync', 'sync');
            Route::get('/{id}/amortissements', 'amortissements')->whereNumber('id');
        });
        Route::middleware(['can:immobilisation.view', 'can:immobilisation.manage'])->group(function () {
            Route::post('/', 'store');
            Route::put('/{id}', 'update')->whereNumber('id');
            Route::delete('/{id}', 'destroy')->whereNumber('id');
            Route::post('/{id}/amortissements', 'enregistrerAmortissement')->whereNumber('id');
        });
    });

    // CatÃƒÂ©gories de dÃƒÂ©penses SYSCOHADA
    Route::get('/categories-depense', [CategorieDepenseController::class, 'index'])
        ->middleware('permission:depense.view');
    Route::post('/categories-depense', [CategorieDepenseController::class, 'store'])
        ->middleware('permission:depense.manage');
    Route::get('/categories-depense/{id}', [CategorieDepenseController::class, 'show'])
        ->middleware('permission:depense.view');
    Route::put('/categories-depense/{id}', [CategorieDepenseController::class, 'update'])
        ->middleware('permission:depense.manage');
    Route::delete('/categories-depense/{id}', [CategorieDepenseController::class, 'destroy'])
        ->middleware('permission:depense.manage');

    // DÃƒÂ©penses / charges d'exploitation
    Route::get('/depenses/sync', [DepenseController::class, 'sync'])
        ->middleware('permission:depense.view');
    Route::get('/depenses/justificatifs/sync', [DocumentJustificatifController::class, 'sync'])
        ->middleware('permission:depense.view');
    Route::get('/depenses', [DepenseController::class, 'index'])
        ->middleware('permission:depense.view');
    Route::post('/depenses', [DepenseController::class, 'store'])
        ->middleware('permission:depense.manage');
    Route::get('/depenses/{id}', [DepenseController::class, 'show'])
        ->middleware('permission:depense.view');
    Route::put('/depenses/{id}', [DepenseController::class, 'update'])
        ->middleware('permission:depense.manage');
    Route::delete('/depenses/{id}', [DepenseController::class, 'destroy'])
        ->middleware('permission:depense.manage');
    Route::prefix('depenses/{id}/justificatif')->where(['id' => '[0-9]+'])
        ->middleware('permission:depense.view')->controller(DocumentJustificatifController::class)->group(function () {
            Route::get('/', 'show');
            Route::get('/fichier', 'telecharger');
            Route::post('/', 'store')->middleware('permission:depense.manage');
            Route::delete('/{documentId}', 'destroy')->whereNumber('documentId')->middleware('permission:depense.manage');
        });

    // DÃƒÂ©clarations de TVA (443 collectÃƒÂ©e / 445 dÃƒÂ©ductible / 444 nette)
    Route::get('/declarations-tva/sync', [DeclarationTvaController::class, 'sync'])
        ->middleware('permission:tva.view');
    Route::get('/declarations-tva/calculer', [DeclarationTvaController::class, 'calculer'])
        ->middleware('permission:tva.view');
    Route::get('/declarations-tva', [DeclarationTvaController::class, 'index'])
        ->middleware('permission:tva.view');
    Route::post('/declarations-tva', [DeclarationTvaController::class, 'store'])
        ->middleware('permission:tva.manage');
    Route::post('/declarations-tva/{id}/declarer', [DeclarationTvaController::class, 'declarer'])
        ->middleware('permission:tva.manage');
    Route::post('/declarations-tva/{id}/payer', [DeclarationTvaController::class, 'payer'])
        ->middleware('permission:tva.manage');
    Route::delete('/declarations-tva/{id}', [DeclarationTvaController::class, 'destroy'])
        ->middleware('permission:tva.manage');
    });
});
