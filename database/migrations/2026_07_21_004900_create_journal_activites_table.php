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
        Schema::create('journal_activites', function (Blueprint $table) {
            $table->id();

            // Contexte multi-tenant
            $table->foreignId('entreprise_id')
                  ->constrained('entreprises')
                  ->cascadeOnDelete();

            // Qui a fait l'action (nullable pour les actions système ou login échoué)
            $table->foreignId('user_id')
                  ->nullable()
                  ->constrained('users')
                  ->nullOnDelete();

            // Type d'action : login, logout, create, update, delete, etc.
            $table->string('action');

            // Sur quel type d'entité : User, Role, Configuration, etc.
            $table->string('entite_type')->nullable();

            // ID de l'entité concernée
            $table->unsignedBigInteger('entite_id')->nullable();

            // Snapshot avant/après modification
            $table->json('valeurs_avant')->nullable();
            $table->json('valeurs_apres')->nullable();

            // Contexte réseau
            $table->string('ip_adresse')->nullable();

            // Résultat de l'action : success, failure
            $table->string('statut')->default('success');

            $table->timestamp('created_at')->useCurrent();
            // Pas de updated_at — le journal est immuable
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('journal_activites');
    }
};
