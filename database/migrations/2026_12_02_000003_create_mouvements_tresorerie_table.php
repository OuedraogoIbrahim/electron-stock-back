<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mouvements_tresorerie', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->string('id_local', 64)->nullable();
            $table->foreignId('compte_tresorerie_id')->constrained('comptes_tresorerie')->cascadeOnDelete();
            $table->date('date_mouvement');
            $table->enum('sens', ['entree', 'sortie']);
            $table->decimal('montant', 14, 2);
            $table->string('libelle', 255);
            $table->enum('type_operation', [
                'vente',
                'achat',
                'depense',
                'apport_capital',
                'emprunt',
                'remboursement_emprunt',
                'virement_interne',
                'frais_bancaire',
                'autre',
            ])->default('autre');
            $table->string('source_type', 60)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('compte_destination_id')->nullable()->constrained('comptes_tresorerie')->nullOnDelete();
            $table->string('reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('user_id')->constrained('users');
            $table->timestamps();

            $table->index(['entreprise_id', 'date_mouvement']);
            $table->index(['entreprise_id', 'compte_tresorerie_id']);
            $table->index(['entreprise_id', 'source_type', 'source_id'], 'idx_mvt_tresorerie_source');
            $table->index(['entreprise_id', 'id_local']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mouvements_tresorerie');
    }
};
