<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')
                ->constrained('entreprises')
                ->cascadeOnDelete();
            $table->string('periode', 7);
            $table->unsignedInteger('messages')->default(0);
            $table->timestamps();

            $table->unique(['entreprise_id', 'periode']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usages');
    }
};
