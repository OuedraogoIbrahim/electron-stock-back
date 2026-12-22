<?php

use App\Http\Controllers\AiChatController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/tests', function (Request $request) {
    return response()->json(["App" => "App SpringBoot"]);
});


//** PARTIE ENTREPRISE */

require __DIR__ .'/entreprise/Auth.php';
require __DIR__ .'/entreprise/Configuration.php';
require __DIR__ .'/entreprise/Entreprise.php';
require __DIR__ .'/entreprise/Utilisateur.php';
require __DIR__ .'/entreprise/Role.php';
require __DIR__ .'/entreprise/Sync.php';
require __DIR__ .'/entreprise/Audit.php';
require __DIR__ .'/entreprise/Entrepot.php';
require __DIR__ .'/entreprise/Produit.php';
require __DIR__ .'/entreprise/MouvementStock.php';
require __DIR__ .'/entreprise/Stock.php';
require __DIR__ .'/entreprise/Inventaire.php';
require __DIR__ .'/entreprise/Client.php';
require __DIR__ .'/entreprise/Caisse.php';
require __DIR__ .'/entreprise/Vente.php';
require __DIR__ .'/entreprise/Fournisseur.php';
require __DIR__ .'/entreprise/Dashboard.php';
require __DIR__ .'/entreprise/Facturation.php';
require __DIR__ .'/entreprise/Finance.php';
require __DIR__ .'/entreprise/Reports.php';
require __DIR__ .'/entreprise/Licence.php';
require __DIR__ .'/superadmin.php';

// ─── Assistant IA ────────────────────────────────────────────────────────────
// L'accès au chat est réservé aux utilisateurs qui possèdent explicitement
// la permission ai.chat (l'administrateur de l'entreprise la contourne).
Route::middleware(['auth:sanctum', 'licence.active', 'plan.feature:ia', 'permission:ai.chat'])->prefix('entreprise')->group(function () {
    Route::post('/ai/chat', AiChatController::class)->name('ai.chat');
});
