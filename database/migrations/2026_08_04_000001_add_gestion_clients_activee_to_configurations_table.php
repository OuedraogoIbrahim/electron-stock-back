<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('configurations', function (Blueprint $table) {
            // $table->boolean('gestion_clients_activee')->default(false)->after('prefixe_numero_vente');
        });
    }

    public function down(): void
    {
        Schema::table('configurations', function (Blueprint $table) {
            // $table->dropColumn('gestion_clients_activee');
        });
    }
};
