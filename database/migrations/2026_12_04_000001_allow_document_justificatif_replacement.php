<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents_justificatifs', function (Blueprint $table) {
            $table->softDeletes();
            $table->uuid('id_depot')->nullable();
            // Une valeur NULL permet de conserver plusieurs anciens justificatifs pour la même dépense.
            $table->unsignedTinyInteger('lien_actif')->nullable()->virtualAs('CASE WHEN deleted_at IS NULL THEN 1 ELSE NULL END');
            $table->unique(['entite_liee_type', 'entite_liee_id', 'lien_actif'], 'justificatifs_entite_actif_unique');
            $table->unique(['entite_liee_type', 'entite_liee_id', 'id_depot'], 'justificatifs_depot_unique');
            $table->dropUnique('justificatifs_entite_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('documents_justificatifs')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('La structure précédente ne peut pas conserver l’historique des justificatifs retirés.');
        }

        Schema::table('documents_justificatifs', function (Blueprint $table) {
            $table->unique(['entite_liee_type', 'entite_liee_id'], 'justificatifs_entite_unique');
            $table->dropUnique('justificatifs_entite_actif_unique');
            $table->dropUnique('justificatifs_depot_unique');
            $table->dropColumn(['lien_actif', 'id_depot', 'deleted_at']);
        });
    }
};
