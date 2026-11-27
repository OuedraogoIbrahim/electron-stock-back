<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CREATED_AT_TABLES = [
        'mouvements_stock',
        'ventes',
        'receptions_fournisseur',
    ];

    private const UPDATED_AT_TABLES = [
        'produits',
        'factures',
        'devis',
        'clients',
        'fournisseurs',
        'categories_produits',
        'sessions_caisse',
        'entrepots',
        'inventaires',
    ];

    public function up(): void
    {
        foreach (self::CREATED_AT_TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->index(['entreprise_id', 'created_at'], "{$table}_sync_created_idx");
            });
        }

        foreach (self::UPDATED_AT_TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->index(['entreprise_id', 'updated_at'], "{$table}_sync_updated_idx");
            });
        }

        if (Schema::hasTable('stocks')) {
            Schema::table('stocks', function (Blueprint $blueprint) {
                $blueprint->index(['entrepot_id', 'updated_at'], 'stocks_sync_updated_idx');
            });
        }
    }

    public function down(): void
    {
        foreach (self::CREATED_AT_TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->dropIndex("{$table}_sync_created_idx");
            });
        }

        foreach (self::UPDATED_AT_TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->dropIndex("{$table}_sync_updated_idx");
            });
        }

        if (Schema::hasTable('stocks')) {
            Schema::table('stocks', function (Blueprint $blueprint) {
                $blueprint->dropIndex('stocks_sync_updated_idx');
            });
        }
    }
};
