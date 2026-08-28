<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clé d'idempotence de la synchronisation offline.
 *
 * Le client génère un `id_local` avant de pousser une écriture faite hors
 * ligne. Si la réponse HTTP est perdue après le commit, le rejeu de l'item
 * retrouve la ligne par (`scope`, `id_local`) au lieu de créer un doublon.
 *
 * Les NULL sont considérés comme distincts par MySQL, PostgreSQL et SQLite :
 * les écritures faites en ligne (sans `id_local`) ne sont donc pas contraintes.
 */
return new class extends Migration
{
    /** table => colonne de cloisonnement de l'index unique */
    private const TABLES = [
        'categories_produits' => 'entreprise_id',
        'produits' => 'entreprise_id',
        'entrepots' => 'entreprise_id',
        'clients' => 'entreprise_id',
        'fournisseurs' => 'entreprise_id',
        'mouvements_stock' => 'entreprise_id',
        'receptions_fournisseur' => 'entreprise_id',
        'ventes' => 'entreprise_id',
        'factures' => 'entreprise_id',
        'devis' => 'entreprise_id',
        'inventaires' => 'entreprise_id',
        'sessions_caisse' => 'entreprise_id',
        // Ces deux tables n'ont pas d'entreprise_id : on cloisonne sur le parent.
        'variantes_produits' => 'produit_id',
        'paiements_dette_fournisseur' => 'reception_fournisseur_id',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table => $scope) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $scope) {
                $blueprint->string('id_local', 64)->nullable()->after('id');
                $blueprint->unique([$scope, 'id_local'], "{$table}_id_local_unique");
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table => $scope) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->dropUnique("{$table}_id_local_unique");
                $blueprint->dropColumn('id_local');
            });
        }
    }
};
