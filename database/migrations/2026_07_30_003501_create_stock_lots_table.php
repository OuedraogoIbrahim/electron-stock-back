<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_lots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('entreprise_id');
            $table->unsignedBigInteger('mouvement_id')->nullable()->comment('Référence au mouvement d\'entrée (null pour les lots amorces)');
            $table->unsignedBigInteger('produit_id');
            $table->unsignedBigInteger('variante_id')->nullable();
            $table->unsignedBigInteger('entrepot_id');
            $table->integer('quantite_initiale');
            $table->integer('quantite_restante');
            $table->decimal('prix_achat_unitaire', 15, 2)->default(0);
            $table->timestamp('created_at')->useCurrent();

            // Index composé pour les requêtes FIFO/LIFO (tri par date sur un triplet)
            $table->index(['produit_id', 'variante_id', 'entrepot_id', 'quantite_restante'], 'stock_lots_produit_variante_entrepot_idx');
            $table->index('entreprise_id');

            $table->foreign('produit_id')->references('id')->on('produits')->onDelete('cascade');
            $table->foreign('entrepot_id')->references('id')->on('entrepots')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_lots');
    }
};
