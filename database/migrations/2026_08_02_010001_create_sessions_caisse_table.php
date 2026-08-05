<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sessions_caisse', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->onDelete('cascade');
            $table->foreignId('entrepot_id')->constrained('entrepots')->onDelete('restrict');
            $table->foreignId('user_id')->constrained('users')->onDelete('restrict');
            $table->enum('statut', ['ouverte', 'fermee'])->default('ouverte');
            $table->decimal('montant_initial', 12, 2)->default(0);
            $table->decimal('montant_final_theorique', 12, 2)->nullable();
            $table->decimal('montant_final_compte', 12, 2)->nullable();
            $table->decimal('ecart', 12, 2)->nullable();
            $table->timestamp('date_ouverture')->useCurrent();
            $table->timestamp('date_fermeture')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions_caisse');
    }
};
