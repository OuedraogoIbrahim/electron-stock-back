<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('depenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->onDelete('cascade');
            $table->string('id_local', 64)->nullable();
            $table->string('numero');
            $table->date('date_depense');
            $table->foreignId('categorie_depense_id')->constrained('categories_depense')->onDelete('restrict');
            $table->foreignId('fournisseur_id')->nullable()->constrained('fournisseurs')->onDelete('set null');
            $table->string('libelle', 255);
            $table->decimal('montant_ht', 12, 2);
            $table->decimal('tva_montant', 12, 2)->default(0);
            $table->decimal('montant_ttc', 12, 2);
            $table->enum('mode_paiement', ['especes', 'mobile_money', 'carte', 'virement', 'cheque', 'credit'])->default('especes');
            $table->enum('statut', ['brouillon', 'validee', 'payee', 'annulee'])->default('validee');
            $table->text('notes')->nullable();
            $table->foreignId('user_id')->constrained('users')->onDelete('restrict');
            $table->timestamps();

            $table->unique(['entreprise_id', 'id_local'], 'depenses_id_local_unique');
            $table->unique(['entreprise_id', 'numero'], 'depenses_entreprise_numero_unique');
            $table->index(['entreprise_id', 'date_depense']);
            $table->index(['entreprise_id', 'statut']);
            $table->index(['entreprise_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('depenses');
    }
};
