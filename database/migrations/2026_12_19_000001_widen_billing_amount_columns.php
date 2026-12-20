<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devis', function (Blueprint $table) {
            $table->decimal('sous_total', 14, 2)->default(0)->change();
            $table->decimal('remise_globale_valeur', 14, 2)->nullable()->change();
            $table->decimal('total_ht', 14, 2)->default(0)->change();
            $table->decimal('tva', 14, 2)->default(0)->change();
            $table->decimal('total_ttc', 14, 2)->default(0)->change();
        });

        Schema::table('lignes_devis', function (Blueprint $table) {
            $table->decimal('prix_unitaire', 14, 2)->change();
            $table->decimal('remise_valeur', 14, 2)->nullable()->change();
            $table->decimal('total_ligne', 14, 2)->change();
        });

        Schema::table('factures', function (Blueprint $table) {
            $table->decimal('sous_total', 14, 2)->default(0)->change();
            $table->decimal('remise_globale_valeur', 14, 2)->nullable()->change();
            $table->decimal('total_ht', 14, 2)->default(0)->change();
            $table->decimal('tva', 14, 2)->default(0)->change();
            $table->decimal('total_ttc', 14, 2)->default(0)->change();
            $table->decimal('montant_paye', 14, 2)->default(0)->change();
        });

        Schema::table('lignes_facture', function (Blueprint $table) {
            $table->decimal('prix_unitaire', 14, 2)->change();
            $table->decimal('remise_valeur', 14, 2)->nullable()->change();
            $table->decimal('total_ligne', 14, 2)->change();
        });

        Schema::table('paiements_facture', function (Blueprint $table) {
            $table->decimal('montant', 14, 2)->change();
        });
    }

    public function down(): void
    {
        Schema::table('paiements_facture', function (Blueprint $table) {
            $table->decimal('montant', 10, 2)->change();
        });

        Schema::table('lignes_facture', function (Blueprint $table) {
            $table->decimal('prix_unitaire', 10, 2)->change();
            $table->decimal('remise_valeur', 10, 2)->nullable()->change();
            $table->decimal('total_ligne', 10, 2)->change();
        });

        Schema::table('factures', function (Blueprint $table) {
            $table->decimal('sous_total', 10, 2)->default(0)->change();
            $table->decimal('remise_globale_valeur', 10, 2)->nullable()->change();
            $table->decimal('total_ht', 10, 2)->default(0)->change();
            $table->decimal('tva', 10, 2)->default(0)->change();
            $table->decimal('total_ttc', 10, 2)->default(0)->change();
            $table->decimal('montant_paye', 10, 2)->default(0)->change();
        });

        Schema::table('lignes_devis', function (Blueprint $table) {
            $table->decimal('prix_unitaire', 10, 2)->change();
            $table->decimal('remise_valeur', 10, 2)->nullable()->change();
            $table->decimal('total_ligne', 10, 2)->change();
        });

        Schema::table('devis', function (Blueprint $table) {
            $table->decimal('sous_total', 10, 2)->default(0)->change();
            $table->decimal('remise_globale_valeur', 10, 2)->nullable()->change();
            $table->decimal('total_ht', 10, 2)->default(0)->change();
            $table->decimal('tva', 10, 2)->default(0)->change();
            $table->decimal('total_ttc', 10, 2)->default(0)->change();
        });
    }
};
