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
        Schema::create('paiements_facture', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facture_id')->nullable(); // Foreign key ajoutée plus tard
            $table->string('mode_paiement'); // especes, carte_bancaire, cheque, virement, mobile_money
            $table->decimal('montant', 10, 2);
            $table->string('reference')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('user_id')->nullable(); // Foreign key ajoutée plus tard
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('paiements_facture');
    }
};
