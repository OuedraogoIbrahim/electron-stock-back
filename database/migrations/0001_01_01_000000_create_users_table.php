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
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')
                ->constrained('entreprises')
                ->onDelete('cascade');

            $table->foreignId('role_id')
                ->constrained('roles')
                ->onDelete('restrict'); // empêche de supprimer un rôle encore utilisé

            $table->string('nom');
            $table->string('prenom')->nullable();
            $table->string('email')->unique()->nullable();  // unique global : sert d'identifiant de login
            $table->string('telephone')->unique()->nullable();
            $table->string('password');          // hash bcrypt/argon2

            $table->boolean('actif')->default(true);
            $table->timestamp('dernier_login_at')->nullable();
            $table->string('dernier_login_ip')->nullable();

            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
    }
};
