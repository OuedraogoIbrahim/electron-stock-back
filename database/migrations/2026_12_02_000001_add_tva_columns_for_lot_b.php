<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('configurations', function (Blueprint $table) {
            $table->boolean('tva_activee')->default(false)->after('gestion_clients_activee');
            $table->decimal('taux_tva_defaut', 5, 2)->default(18.00)->after('tva_activee');
        });

        Schema::table('produits', function (Blueprint $table) {
            $table->decimal('taux_tva', 5, 2)->nullable()->after('prix_vente');
        });

        Schema::table('ventes', function (Blueprint $table) {
            $table->decimal('total_ht', 14, 2)->default(0)->after('remise_globale_valeur');
            $table->decimal('tva_montant', 14, 2)->default(0)->after('total_ht');
        });

        Schema::table('lignes_vente', function (Blueprint $table) {
            $table->decimal('taux_tva', 5, 2)->default(0)->after('total_ligne');
            $table->decimal('tva_montant', 14, 2)->default(0)->after('taux_tva');
        });

        Schema::table('receptions_fournisseur', function (Blueprint $table) {
            $table->decimal('total_ht', 14, 2)->default(0)->after('remise');
            $table->decimal('tva_montant', 14, 2)->default(0)->after('total_ht');
        });

        // Initialiser total_ht = total pour les données existantes
        DB::table('ventes')->where('total_ht', 0)->update(['total_ht' => DB::raw('total')]);
        DB::table('receptions_fournisseur')->where('total_ht', 0)->update(['total_ht' => DB::raw('montant_total')]);
    }

    public function down(): void
    {
        Schema::table('receptions_fournisseur', function (Blueprint $table) {
            $table->dropColumn(['total_ht', 'tva_montant']);
        });

        Schema::table('lignes_vente', function (Blueprint $table) {
            $table->dropColumn(['taux_tva', 'tva_montant']);
        });

        Schema::table('ventes', function (Blueprint $table) {
            $table->dropColumn(['total_ht', 'tva_montant']);
        });

        Schema::table('produits', function (Blueprint $table) {
            $table->dropColumn('taux_tva');
        });

        Schema::table('configurations', function (Blueprint $table) {
            $table->dropColumn(['tva_activee', 'taux_tva_defaut']);
        });
    }
};
