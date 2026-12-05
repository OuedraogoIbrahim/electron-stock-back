<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents_justificatifs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('entite_liee_type');
            $table->unsignedBigInteger('entite_liee_id');
            $table->string('nom');
            $table->string('type_mime', 80);
            $table->unsignedInteger('taille_octets');
            $table->char('sha256', 64);
            $table->string('chemin');
            $table->date('conserver_jusqu_au');
            $table->timestamps();

            $table->unique(['entite_liee_type', 'entite_liee_id'], 'justificatifs_entite_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documents_justificatifs');
    }
};
