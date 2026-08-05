<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mouvements_stock', function (Blueprint $table) {
            $table->id();

            $table->foreignId('entreprise_id')->constrained('entreprises')->onDelete('cascade');
            $table->foreignId('produit_id')->constrained('produits')->onDelete('restrict');
            $table->foreignId('variante_id')->nullable()->constrained('variantes_produits')->onDelete('restrict');
            $table->foreignId('entrepot_id')->constrained('entrepots')->onDelete('restrict');
            $table->foreignId('entrepot_destination_id')->nullable()->constrained('entrepots')->onDelete('restrict');

            $table->enum('type', ['entree', 'sortie', 'transfert', 'ajustement']);
            $table->unsignedInteger('quantite');

            $table->decimal('prix_achat_unitaire', 12, 2)->nullable();
            $table->decimal('cout_moyen_pondere_apres', 12, 2)->nullable();

            $table->string('motif')->nullable();

            $table->string('source_type')->default('manuel');
            $table->unsignedBigInteger('source_id')->nullable();

            $table->foreignId('user_id')->constrained('users')->onDelete('restrict');

            // Pas de timestamps() classique : uniquement created_at, volontairement.
            // Un mouvement, une fois créé, n'est jamais modifié — seulement compensé par un mouvement inverse.
            $table->timestamp('created_at')->useCurrent();

            $table->index(['entreprise_id', 'produit_id', 'entrepot_id']);
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mouvements_stock');
    }
};
