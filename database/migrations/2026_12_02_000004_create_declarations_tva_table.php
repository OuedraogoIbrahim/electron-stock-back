<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('declarations_tva', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->string('id_local', 64)->nullable();
            $table->string('numero', 50);
            $table->date('periode_debut');
            $table->date('periode_fin');
            $table->decimal('chiffre_affaires_ht', 14, 2)->default(0);
            $table->decimal('tva_collectee', 14, 2)->default(0);          // 443
            $table->decimal('tva_deductible_achats', 14, 2)->default(0);  // 445
            $table->decimal('tva_deductible_depenses', 14, 2)->default(0); // 445
            $table->decimal('tva_deductible_totale', 14, 2)->default(0);
            $table->decimal('credit_tva_anterieur', 14, 2)->default(0);
            $table->decimal('tva_nette_a_payer', 14, 2)->default(0);      // 444
            $table->decimal('credit_tva_a_reporter', 14, 2)->default(0);
            $table->enum('statut', ['brouillon', 'declaree', 'payee'])->default('brouillon');
            $table->date('date_declaration')->nullable();
            $table->date('date_paiement')->nullable();
            $table->string('mode_paiement', 30)->nullable();
            $table->foreignId('compte_tresorerie_id')->nullable()->constrained('comptes_tresorerie')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('user_id')->constrained('users');
            $table->timestamps();

            $table->unique(['entreprise_id', 'numero']);
            $table->index(['entreprise_id', 'periode_debut', 'periode_fin']);
            $table->index(['entreprise_id', 'id_local']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('declarations_tva');
    }
};
