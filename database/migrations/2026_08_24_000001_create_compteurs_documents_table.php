<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('compteurs_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained()->cascadeOnDelete();
            // vente, avoir, facture, devis
            $table->string('type', 30);
            // Préfixe effectif au moment de la réservation (issu de configurations).
            // Un changement de préfixe repart donc sur un compteur neuf.
            $table->string('prefixe', 40);
            // '2026' (annuel) ou '202608' (mensuel) selon le type de document
            $table->string('periode', 10);
            $table->unsignedBigInteger('dernier_numero')->default(0);
            $table->timestamps();

            $table->unique(
                ['entreprise_id', 'type', 'prefixe', 'periode'],
                'compteurs_documents_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compteurs_documents');
    }
};
