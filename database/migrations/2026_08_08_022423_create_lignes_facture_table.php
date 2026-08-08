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
        Schema::create('lignes_facture', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facture_id')->nullable(); // Foreign key ajoutée plus tard
            $table->foreignId('produit_id')->nullable(); // Foreign key ajoutée plus tard
            $table->foreignId('variante_id')->nullable();
            $table->string('designation');
            $table->integer('quantite');
            $table->decimal('prix_unitaire', 10, 2);
            $table->string('remise_type')->nullable(); // pourcentage, montant
            $table->decimal('remise_valeur', 10, 2)->nullable();
            $table->decimal('total_ligne', 10, 2);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lignes_facture');
    }
};
