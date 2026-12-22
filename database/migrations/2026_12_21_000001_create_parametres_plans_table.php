<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parametres_plans', function (Blueprint $table) {
            $table->string('plan')->primary();
            $table->unsignedBigInteger('prix_1_mois')->nullable();
            $table->unsignedBigInteger('prix_6_mois')->nullable();
            $table->unsignedBigInteger('prix_12_mois')->nullable();
            $table->unsignedInteger('entrepots')->nullable();
            $table->unsignedInteger('utilisateurs')->nullable();
            $table->unsignedInteger('messages_ia_mois')->nullable();
            $table->unsignedInteger('essai_jours')->nullable();
            $table->timestamps();
        });

        $maintenant = now();

        DB::table('parametres_plans')->insert([
            [
                'plan' => 'essai',
                'prix_1_mois' => null,
                'prix_6_mois' => null,
                'prix_12_mois' => null,
                'entrepots' => 3,
                'utilisateurs' => 3,
                'messages_ia_mois' => 300,
                'essai_jours' => 14,
                'created_at' => $maintenant,
                'updated_at' => $maintenant,
            ],
            [
                'plan' => 'pro',
                'prix_1_mois' => 10000,
                'prix_6_mois' => 55000,
                'prix_12_mois' => 95000,
                'entrepots' => 3,
                'utilisateurs' => 3,
                'messages_ia_mois' => 0,
                'essai_jours' => null,
                'created_at' => $maintenant,
                'updated_at' => $maintenant,
            ],
            [
                'plan' => 'business',
                'prix_1_mois' => 25000,
                'prix_6_mois' => 120000,
                'prix_12_mois' => 200000,
                'entrepots' => null,
                'utilisateurs' => null,
                'messages_ia_mois' => 300,
                'essai_jours' => null,
                'created_at' => $maintenant,
                'updated_at' => $maintenant,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('parametres_plans');
    }
};
