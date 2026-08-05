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
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            // nullable : un rôle "système" (null) est visible par toutes les entreprises
            // un rôle personnalisé appartient à une seule entreprise
            $table->foreignId('entreprise_id')
                ->nullable()
                ->constrained('entreprises')
                ->onDelete('cascade');

            $table->string('nom');           // ex: "Magasinier"
            $table->string('slug');          // ex: "magasinier"
            $table->string('description')->nullable();
            $table->boolean('est_systeme')->default(false); // rôle prédéfini, non supprimable
            $table->unique(['entreprise_id', 'slug']);

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('roles');
    }
};
