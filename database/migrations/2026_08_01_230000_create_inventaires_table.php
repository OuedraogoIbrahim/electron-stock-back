<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventaires', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->onDelete('cascade');
            $table->foreignId('entrepot_id')->constrained('entrepots')->onDelete('restrict');
            $table->foreignId('categorie_id')->nullable()->constrained('categories_produits')->onDelete('restrict');

            $table->enum('statut', ['brouillon', 'en_cours', 'termine', 'valide', 'annule'])->default('en_cours');

            $table->foreignId('user_id')->constrained('users')->onDelete('restrict');

            $table->timestamp('date_ouverture')->useCurrent();
            $table->timestamp('date_cloture')->nullable();

            $table->timestamps();

            // Index pour requêtes fréquentes
            $table->index(['entreprise_id', 'statut']);
            $table->index(['entrepot_id', 'statut']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventaires');
    }
};
