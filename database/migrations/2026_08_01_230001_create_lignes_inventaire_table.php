<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lignes_inventaire', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventaire_id')->constrained('inventaires')->onDelete('cascade');
            $table->foreignId('produit_id')->constrained('produits')->onDelete('restrict');
            $table->foreignId('variante_id')->nullable()->constrained('variantes_produits')->onDelete('restrict');

            $table->integer('quantite_theorique_ouverture')->default(0);
            $table->integer('quantite_comptee')->nullable();
            $table->boolean('ecart_confirme')->default(false);

            $table->foreignId('user_id')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('compte_le')->nullable();

            $table->timestamps();

            // Un produit/variante ne peut apparaître qu'une fois par inventaire
            $table->unique(['inventaire_id', 'produit_id', 'variante_id'], 'lignes_inventaire_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lignes_inventaire');
    }
};
