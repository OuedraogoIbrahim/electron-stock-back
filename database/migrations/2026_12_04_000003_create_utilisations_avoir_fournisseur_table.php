<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('utilisations_avoir_fournisseur', function (Blueprint $table) {
            $table->id();
            $table->foreignId('retour_fournisseur_id')->constrained('retours_fournisseur', indexName: 'utilisation_avoir_retour_fk')->restrictOnDelete();
            $table->foreignId('reception_fournisseur_id')->nullable()->constrained('receptions_fournisseur', indexName: 'utilisation_avoir_reception_fk')->restrictOnDelete();
            $table->foreignId('compte_tresorerie_id')->nullable()->constrained('comptes_tresorerie', indexName: 'utilisation_avoir_compte_fk')->restrictOnDelete();
            $table->foreignId('user_id')->constrained(indexName: 'utilisation_avoir_user_fk')->restrictOnDelete();
            $table->uuid('id_local');
            $table->enum('type', ['imputation', 'remboursement']);
            $table->date('date_operation');
            $table->decimal('montant', 12, 2);
            $table->string('reference', 100)->nullable();
            $table->timestamps();
            $table->unique(['retour_fournisseur_id', 'id_local'], 'utilisation_avoir_id_local_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('utilisations_avoir_fournisseur');
    }
};
