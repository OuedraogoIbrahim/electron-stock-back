<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sessions_caisse', function (Blueprint $table) {
            $table->decimal('montant_especes', 12, 2)->nullable()->after('montant_initial');
            $table->decimal('montant_mobile_money', 12, 2)->nullable()->after('montant_especes');
            $table->decimal('montant_carte', 12, 2)->nullable()->after('montant_mobile_money');
            $table->decimal('montant_virement', 12, 2)->nullable()->after('montant_carte');
            $table->decimal('montant_credit', 12, 2)->nullable()->after('montant_virement');
        });
    }

    public function down(): void
    {
        Schema::table('sessions_caisse', function (Blueprint $table) {
            $table->dropColumn([
                'montant_especes',
                'montant_mobile_money',
                'montant_carte',
                'montant_virement',
                'montant_credit',
            ]);
        });
    }
};
