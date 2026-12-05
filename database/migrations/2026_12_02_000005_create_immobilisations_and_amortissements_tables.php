<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('immobilisations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('id_local', 64)->nullable();
            $table->string('numero', 32);
            $table->string('libelle');
            $table->string('compte_syscohada', 8);
            $table->date('date_acquisition');
            $table->date('date_mise_en_service');
            $table->decimal('valeur_acquisition', 12, 2);
            $table->decimal('valeur_residuelle', 12, 2)->default(0);
            $table->unsignedSmallInteger('duree_mois');
            $table->boolean('annulee')->default(false);
            $table->timestamps();

            $table->unique(['entreprise_id', 'id_local']);
            $table->unique(['entreprise_id', 'numero']);
            $table->index(['entreprise_id', 'updated_at']);
        });

        Schema::create('amortissements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained()->cascadeOnDelete();
            $table->foreignId('immobilisation_id')->constrained('immobilisations')->cascadeOnDelete();
            $table->date('periode_debut');
            $table->date('periode_fin');
            $table->decimal('dotation', 12, 2);
            $table->decimal('cumul', 12, 2);
            $table->decimal('valeur_nette_comptable', 12, 2);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamps();

            $table->unique(['immobilisation_id', 'periode_fin']);
            $table->index(['entreprise_id', 'periode_fin']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('amortissements');
        Schema::dropIfExists('immobilisations');
    }
};
