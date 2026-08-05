<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ventes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->onDelete('cascade');
            $table->foreignId('entrepot_id')->constrained('entrepots')->onDelete('restrict');
            $table->foreignId('client_id')->nullable()->constrained('clients')->onDelete('restrict');
            $table->foreignId('session_caisse_id')->nullable()->constrained('sessions_caisse')->onDelete('restrict');
            $table->string('numero')->unique();
            $table->enum('type', ['vente', 'avoir'])->default('vente');
            $table->foreignId('vente_origine_id')->nullable()->constrained('ventes')->onDelete('restrict');
            $table->enum('statut', ['validee', 'annulee'])->default('validee');
            $table->decimal('sous_total', 12, 2)->default(0);
            $table->enum('remise_globale_type', ['montant', 'pourcentage'])->nullable();
            $table->decimal('remise_globale_valeur', 12, 2)->nullable();
            $table->decimal('total', 12, 2)->default(0);
            $table->enum('statut_paiement', ['payee', 'partielle', 'impayee'])->default('impayee');
            $table->decimal('montant_paye', 12, 2)->default(0);
            $table->foreignId('user_id')->constrained('users')->onDelete('restrict');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['entreprise_id', 'client_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ventes');
    }
};
