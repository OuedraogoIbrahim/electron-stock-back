<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paiements_vente', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vente_id')->constrained('ventes')->onDelete('cascade');
            $table->enum('mode_paiement', ['especes', 'mobile_money', 'carte', 'virement', 'credit']);
            $table->decimal('montant', 12, 2);
            $table->decimal('recu_de', 12, 2)->nullable();
            $table->decimal('rendu', 12, 2)->nullable();
            $table->foreignId('user_id')->constrained('users')->onDelete('restrict');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paiements_vente');
    }
};
