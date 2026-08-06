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
        Schema::table('receptions_fournisseur', function (Blueprint $table) {
            $table->decimal('remise', 12, 2)->default(0)->after('reference_facture');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('receptions_fournisseur', function (Blueprint $table) {
            $table->dropColumn('remise');
        });
    }
};
