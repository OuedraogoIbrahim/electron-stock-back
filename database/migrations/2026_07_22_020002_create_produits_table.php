<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('produits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->onDelete('cascade');
            $table->foreignId('categorie_id')->constrained('categories_produits')->onDelete('restrict');

            $table->string('nom');
            $table->text('description')->nullable();
            $table->string('code_barre')->nullable();
            $table->string('unite_mesure')->default('pièce');

            $table->decimal('prix_achat', 12, 2)->default(0);
            $table->decimal('prix_vente', 12, 2)->default(0);

            $table->string('photo')->nullable();
            $table->boolean('a_variantes')->default(false);
            $table->unsignedInteger('seuil_alerte_stock')->nullable();

            $table->boolean('actif')->default(true);
            $table->timestamps();

            // code-barres unique par entreprise (pas globalement)
            $table->unique(['entreprise_id', 'code_barre']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('produits');
    }
};
