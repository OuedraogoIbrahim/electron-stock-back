<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comptes_tresorerie', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->string('id_local', 64)->nullable();
            $table->string('libelle', 120);
            $table->enum('type', ['caisse', 'banque', 'mobile_money'])->default('caisse');
            $table->string('numero_compte', 80)->nullable();
            $table->decimal('solde_initial', 14, 2)->default(0);
            $table->string('devise', 10)->default('XOF');
            $table->boolean('est_defaut')->default(false);
            $table->boolean('actif')->default(true);
            $table->timestamps();

            $table->index(['entreprise_id', 'type']);
            $table->index(['entreprise_id', 'id_local']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comptes_tresorerie');
    }
};
