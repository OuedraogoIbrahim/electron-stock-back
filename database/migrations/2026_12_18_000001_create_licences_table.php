<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('licences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')
                ->unique()
                ->constrained('entreprises')
                ->cascadeOnDelete();

            $table->string('reference')->unique();
            $table->string('plan')->default('standard');
            $table->dateTime('date_debut');
            $table->dateTime('date_expiration')->index();

            // active | revoquee
            $table->string('statut', 20)->default('active')->index();
            $table->dateTime('revoquee_at')->nullable();
            $table->string('motif_revocation', 500)->nullable();

            $table->dateTime('derniere_verification_at')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('licences');
    }
};
