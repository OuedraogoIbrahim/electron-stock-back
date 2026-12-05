<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories_depense', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->onDelete('cascade');
            $table->string('id_local', 64)->nullable();
            $table->string('nom', 150);
            $table->string('code_syscohada', 20)->nullable();
            $table->text('description')->nullable();
            $table->boolean('est_systeme')->default(false);
            $table->boolean('actif')->default(true);
            $table->timestamps();

            $table->unique(['entreprise_id', 'id_local'], 'categories_depense_id_local_unique');
            $table->index(['entreprise_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categories_depense');
    }
};
