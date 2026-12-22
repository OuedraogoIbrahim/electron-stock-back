<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Aligne le palier Pro existant sur les nouveaux tarifs par défaut,
        // sans écraser une éventuelle personnalisation déjà effectuée par le
        // superadministrateur.
        DB::table('parametres_plans')
            ->where('plan', 'pro')
            ->where('prix_6_mois', 50000)
            ->where('prix_12_mois', 85000)
            ->update([
                'prix_6_mois' => 55000,
                'prix_12_mois' => 95000,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('parametres_plans')
            ->where('plan', 'pro')
            ->where('prix_6_mois', 55000)
            ->where('prix_12_mois', 95000)
            ->update([
                'prix_6_mois' => 50000,
                'prix_12_mois' => 85000,
                'updated_at' => now(),
            ]);
    }
};
