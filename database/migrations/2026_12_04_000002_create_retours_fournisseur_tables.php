<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receptions_fournisseur', function (Blueprint $table) {
            $table->decimal('montant_avoirs_imputes', 12, 2)->default(0);
            $table->timestamp('updated_at')->nullable();
            $table->index(['entreprise_id', 'updated_at'], 'receptions_fournisseur_updated_index');
        });
        DB::table('receptions_fournisseur')->update(['updated_at' => DB::raw('created_at')]);

        Schema::create('retours_fournisseur', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reception_fournisseur_id')->constrained('receptions_fournisseur')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('id_local');
            $table->string('numero');
            $table->date('date_avoir');
            $table->string('reference_avoir', 150)->nullable();
            $table->string('motif');
            $table->decimal('montant_ht', 12, 2);
            $table->decimal('tva_montant', 12, 2);
            $table->decimal('montant_ttc', 12, 2);
            $table->decimal('montant_impute', 12, 2);
            $table->timestamps();
            $table->unique(['reception_fournisseur_id', 'id_local'], 'retours_fournisseur_id_local_unique');
            $table->unique(['entreprise_id', 'numero']);
            $table->index(['entreprise_id', 'date_avoir']);
        });

        Schema::create('lignes_retour_fournisseur', function (Blueprint $table) {
            $table->id();
            $table->foreignId('retour_fournisseur_id')->constrained('retours_fournisseur')->cascadeOnDelete();
            $table->foreignId('ligne_reception_fournisseur_id')->constrained('lignes_reception_fournisseur')->restrictOnDelete();
            $table->unsignedInteger('quantite');
            $table->unique(['retour_fournisseur_id', 'ligne_reception_fournisseur_id'], 'retours_fournisseur_ligne_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lignes_retour_fournisseur');
        Schema::dropIfExists('retours_fournisseur');
        Schema::table('receptions_fournisseur', function (Blueprint $table) {
            $table->dropIndex('receptions_fournisseur_updated_index');
            $table->dropColumn(['montant_avoirs_imputes', 'updated_at']);
        });
    }
};
