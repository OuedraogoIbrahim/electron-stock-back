<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('configurations', function (Blueprint $table) {
            $table->unsignedInteger('seuil_alerte_ecart_inventaire_pourcentage')
                ->default(20)
                ->after('autoriser_stock_negatif');
        });
    }

    public function down(): void
    {
        Schema::table('configurations', function (Blueprint $table) {
            $table->dropColumn('seuil_alerte_ecart_inventaire_pourcentage');
        });
    }
};
