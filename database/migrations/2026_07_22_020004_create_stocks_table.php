<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('produit_id')->constrained('produits')->onDelete('cascade');
            $table->foreignId('variante_id')->nullable()->constrained('variantes_produits')->onDelete('cascade');
            $table->foreignId('entrepot_id')->constrained('entrepots')->onDelete('cascade');

            $table->integer('quantite')->default(0);
            $table->unsignedInteger('seuil_alerte')->nullable();

            $table->timestamps();

            // Un seul enregistrement par triplet produit/variante/entrepôt
            $table->unique(['produit_id', 'variante_id', 'entrepot_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stocks');
    }
};
