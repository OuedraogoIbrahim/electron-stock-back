<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receptions_fournisseur', function (Blueprint $table) {
            $table->json('taux_tva_appliques')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('receptions_fournisseur', function (Blueprint $table) {
            $table->dropColumn('taux_tva_appliques');
        });
    }
};
