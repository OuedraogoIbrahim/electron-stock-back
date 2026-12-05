<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exercices_comptables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->date('date_debut');
            $table->date('date_fin');
            $table->string('statut', 16)->default('brouillon');
            $table->unsignedInteger('version')->default(1);
            $table->decimal('capital_initial', 16, 2)->default(0);
            $table->decimal('report_a_nouveau', 16, 2)->default(0);
            $table->decimal('resultat_net', 16, 2)->nullable();
            $table->timestamp('date_ouverture')->nullable();
            $table->timestamp('date_cloture')->nullable();
            $table->timestamps();
            $table->index(['entreprise_id', 'date_debut', 'date_fin']);
        });

        Schema::create('soldes_ouverture', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exercice_comptable_id')->constrained('exercices_comptables')->cascadeOnDelete();
            $table->string('compte_syscohada', 8);
            $table->string('libelle');
            $table->decimal('debit', 12, 2);
            $table->decimal('credit', 12, 2);
            $table->timestamps();
            $table->unique(['exercice_comptable_id', 'compte_syscohada'], 'soldes_ouverture_exercice_compte_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soldes_ouverture');
        Schema::dropIfExists('exercices_comptables');
    }
};
