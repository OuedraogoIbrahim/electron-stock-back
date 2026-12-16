<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, string> */
    private const INDEXES = [
        'users' => 'users_sync_updated_idx',
        'roles' => 'roles_sync_updated_idx',
        'permissions' => 'permissions_sync_updated_idx',
        'comptes_tresorerie' => 'comptes_tresorerie_sync_updated_idx',
        'mouvements_tresorerie' => 'mouvements_tresorerie_sync_updated_idx',
        'declarations_tva' => 'declarations_tva_sync_updated_idx',
    ];

    public function up(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                $table->index(['entreprise_id', 'updated_at'], 'users_sync_updated_idx');
            });
        }

        if (Schema::hasTable('roles')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->index(['entreprise_id', 'updated_at'], 'roles_sync_updated_idx');
            });
        }

        if (Schema::hasTable('permissions')) {
            Schema::table('permissions', function (Blueprint $table) {
                $table->index('updated_at', 'permissions_sync_updated_idx');
            });
        }

        foreach (['comptes_tresorerie', 'mouvements_tresorerie', 'declarations_tva'] as $nomTable) {
            if (! Schema::hasTable($nomTable)) {
                continue;
            }

            Schema::table($nomTable, function (Blueprint $table) use ($nomTable) {
                $table->index(['entreprise_id', 'updated_at'], "{$nomTable}_sync_updated_idx");
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $nomTable => $nomIndex) {
            if (! Schema::hasTable($nomTable)) {
                continue;
            }

            Schema::table($nomTable, function (Blueprint $table) use ($nomIndex) {
                $table->dropIndex($nomIndex);
            });
        }
    }
};
