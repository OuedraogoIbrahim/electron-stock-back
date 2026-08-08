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
        Schema::create('configurations', function (Blueprint $table) {
            $table->id();
             $table->foreignId('entreprise_id')
                ->constrained('entreprises')
                ->onDelete('cascade');

            // Authentification
            $table->enum('mode_authentification_hors_ligne', ['souple', 'stricte'])
                ->default('souple');
            $table->unsignedInteger('duree_tolerance_token_expire_heures')
                ->default(24);

            // Paramètres régionaux
            $table->string('devise_defaut', 10)->default('XOF');
            $table->string('format_date', 20)->default('DD/MM/YYYY');

            // Paramètres stock
            $table->unsignedInteger('seuil_alerte_stock_defaut')->default(10);
            $table->enum('methode_valorisation_stock', ['FIFO', 'LIFO', 'CMP'])
                ->default('CMP');

            // Facturation
            $table->string('prefixe_numero_facture')->default('FAC');
            $table->string('prefixe_numero_devis')->default('DEV');
            $table->decimal('tva_defaut', 5, 2)->default(0);
            $table->text('mentions_legales_facture')->nullable();
            $table->string('conditions_paiement_defaut')->nullable();
            $table->unsignedInteger('delai_paiement_defaut_jours')->default(30);

            // Gestion clients
            $table->boolean('gestion_clients_activee')->default(false);
            $table->boolean('sessions_caisse_obligatoires')->default(false);

                 // Une seule configuration par entreprise
            $table->unique('entreprise_id');
            
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('configurations');
    }
};
