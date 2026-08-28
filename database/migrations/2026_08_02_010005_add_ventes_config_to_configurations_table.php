<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('configurations', function (Blueprint $table) {
            // $table->boolean('sessions_caisse_obligatoires')->default(false)->after('seuil_alerte_ecart_inventaire_pourcentage');
            $table->string('prefixe_numero_vente')->default('VTE')->after('sessions_caisse_obligatoires');
        });
    }

    public function down(): void
    {
        Schema::table('configurations', function (Blueprint $table) {
            $table->dropColumn(['sessions_caisse_obligatoires', 'prefixe_numero_vente']);
        });
    }
};
