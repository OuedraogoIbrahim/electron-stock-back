<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paiements_dette_fournisseur', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reception_fournisseur_id')->constrained('receptions_fournisseur')->onDelete('cascade');

            $table->decimal('montant', 12, 2);
            $table->enum('mode_paiement', ['especes', 'mobile_money', 'carte', 'virement']);
            $table->date('date_paiement');
            $table->string('reference')->nullable();

            $table->foreignId('user_id')->constrained('users')->onDelete('restrict');

            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paiements_dette_fournisseur');
    }
};
