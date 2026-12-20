<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activations_licence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')
                ->constrained('entreprises')
                ->cascadeOnDelete();

            $table->string('machine_id', 128);
            $table->string('nom_machine', 255)->nullable();
            $table->string('version_app', 50)->nullable();
            $table->dateTime('derniere_connexion_at')->nullable();
            $table->timestamps();

            $table->unique(['entreprise_id', 'machine_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activations_licence');
    }
};
