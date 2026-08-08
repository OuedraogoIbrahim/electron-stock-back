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
        Schema::create('factures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->nullable();
            $table->string('numero')->unique();
            $table->date('date_emission');
            $table->date('date_echeance')->nullable();
            $table->string('statut')->default('brouillon'); // brouillon, envoyee, payee, annulee
            $table->boolean('client_comptant')->default(false);
            $table->foreignId('client_id')->nullable(); // Foreign key ajoutée plus tard
            $table->foreignId('vente_id')->nullable(); // Foreign key ajoutée plus tard
            $table->decimal('sous_total', 10, 2)->default(0);
            $table->string('remise_globale_type')->nullable(); // pourcentage, montant
            $table->decimal('remise_globale_valeur', 10, 2)->nullable();
            $table->decimal('total_ht', 10, 2)->default(0);
            $table->decimal('tva', 10, 2)->default(0);
            $table->decimal('total_ttc', 10, 2)->default(0);
            $table->string('statut_paiement')->default('impayee'); // payee, partielle, impayee
            $table->decimal('montant_paye', 10, 2)->default(0);
            $table->text('notes')->nullable();
            $table->text('conditions_paiement')->nullable();
            $table->foreignId('user_id')->nullable(); // Foreign key ajoutée plus tard
            $table->timestamps();
            $table->softDeletes();
            $table->index('entreprise_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('factures');
    }
};
