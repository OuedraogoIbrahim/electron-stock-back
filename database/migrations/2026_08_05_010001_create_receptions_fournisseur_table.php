<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receptions_fournisseur', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->onDelete('cascade');
            $table->foreignId('fournisseur_id')->constrained('fournisseurs')->onDelete('restrict');
            $table->foreignId('entrepot_id')->constrained('entrepots')->onDelete('restrict');

            $table->string('reference_facture')->nullable();

            $table->decimal('montant_total', 12, 2)->default(0);
            $table->enum('statut_paiement', ['payee', 'partielle', 'impayee'])->default('impayee');
            $table->decimal('montant_paye', 12, 2)->default(0);

            $table->foreignId('user_id')->constrained('users')->onDelete('restrict');

            $table->timestamp('created_at')->useCurrent();

            $table->index(['entreprise_id', 'fournisseur_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receptions_fournisseur');
    }
};
