<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('entreprises', function (Blueprint $table) {
            // Informations légales
            $table->string('ifu')->nullable()->after('email');
            $table->string('rccm')->nullable()->after('ifu');
            $table->string('regime_fiscal')->nullable()->after('rccm');
            
            // Coordonnées de paiement
            $table->string('mobile_money')->nullable()->after('regime_fiscal');
            $table->string('nom_banque')->nullable()->after('mobile_money');
            $table->string('iban')->nullable()->after('nom_banque');
            $table->string('rib')->nullable()->after('iban');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('entreprises', function (Blueprint $table) {
            $table->dropColumn([
                'ifu',
                'rccm', 
                'regime_fiscal',
                'mobile_money',
                'nom_banque',
                'iban',
                'rib'
            ]);
        });
    }
};
