<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cloisonne l'unicité des numéros de documents par entreprise.
 *
 * `NumerotationService` compte par entreprise : la ligne de `compteurs_documents`
 * est clé sur `entreprise_id`, et l'amorçage (`dernierSequentielExistant`) ne
 * regarde que les documents de l'entreprise concernée. L'index unique posé à la
 * création des tables était en revanche global sur `numero`.
 *
 * Conséquence : la deuxième entreprise à émettre son premier document de l'année
 * réclame `VTE-2026-000001`, déjà attribué à une autre entreprise, et l'insertion
 * casse sur une 1062 au milieu de la transaction de vente. Le préfixe par défaut
 * étant `VTE` pour tout le monde (`configurations.prefixe_numero_vente`), la
 * collision est certaine, pas seulement probable.
 *
 * Note : `factures.entreprise_id` et `devis.entreprise_id` sont nullable. Les NULL
 * étant distincts dans un index unique, une ligne sans entreprise n'est plus
 * contrainte sur son numéro — cas qui ne doit pas exister, toutes les écritures
 * passant par un utilisateur authentifié.
 */
return new class extends Migration
{
    private const TABLES = ['ventes', 'factures', 'devis'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->dropUnique("{$table}_numero_unique");
                $blueprint->unique(['entreprise_id', 'numero'], "{$table}_entreprise_numero_unique");
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->dropUnique("{$table}_entreprise_numero_unique");
                $blueprint->unique('numero', "{$table}_numero_unique");
            });
        }
    }
};
