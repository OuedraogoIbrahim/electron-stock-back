<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('variantes_produits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('produit_id')->constrained('produits')->onDelete('cascade');

            $table->string('nom'); // ex: "Rouge - M"
            $table->string('code_barre')->nullable();
            $table->json('attributs')->nullable(); // ex: {"couleur": "Rouge", "taille": "M"}

            $table->decimal('prix_achat', 12, 2)->nullable();
            $table->decimal('prix_vente', 12, 2)->nullable();

            $table->boolean('actif')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('variantes_produits');
    }
};
