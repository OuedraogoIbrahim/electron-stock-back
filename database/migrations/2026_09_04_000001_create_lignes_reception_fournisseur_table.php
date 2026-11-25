<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Détail des lignes de réception fournisseur (B7 — correctif de fond).
 *
 * Le serveur ne stockait pas ces lignes : `ReceptionFournisseurService::creer()`
 * convertissait chaque ligne en mouvement de stock ('entree', `source_type` =
 * 'reception_fournisseur') et ne conservait rien d'autre, alors que la base
 * locale possède une vraie table peuplée. `exportComplet` renvoyait donc `[]`,
 * ce qui vidait la table locale à chaque réimport ; le contournement du
 * 2026-08-31 la reconstituait depuis `mouvements_stock`. Cette migration
 * supprime la divergence de schéma à sa source.
 *
 * Deux colonnes du schéma local sont volontairement absentes ici.
 *
 * Pas d'`entreprise_id` : comme `lignes_vente`, `lignes_facture` et
 * `lignes_devis`, la table est cloisonnée par son parent. C'est ce que suppose
 * `exportComplet` (un `whereIn` sur les ids d'une requête déjà cloisonnée) et
 * ce que reproduit le schéma local.
 *
 * Pas d'`id_local` : une ligne ne voyage jamais seule dans la file de
 * synchronisation, elle accompagne sa réception, dont l'`id_local` garantit
 * déjà l'idempotence de toute l'écriture (`HandlesIdempotency::creerIdempotent`
 * dans `ReceptionFournisseurController::store`). Une colonne que rien ne
 * remplirait ferait croire à une clé d'idempotence par ligne qui n'existe pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lignes_reception_fournisseur', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reception_fournisseur_id')
                ->constrained('receptions_fournisseur')
                ->onDelete('cascade');
            $table->foreignId('produit_id')->constrained('produits')->onDelete('restrict');
            $table->foreignId('variante_id')->nullable()->constrained('variantes_produits')->onDelete('restrict');

            $table->unsignedInteger('quantite');
            $table->decimal('prix_achat_unitaire', 12, 2);

            // Même parti que `mouvements_stock` et `lignes_vente` : une ligne de
            // réception n'est jamais modifiée, seulement compensée.
            $table->timestamp('created_at')->useCurrent();
        });

        // Reprise des réceptions déjà en base. Sans elle, `exportComplet` cessant
        // de reconstituer les lignes depuis `mouvements_stock`, tout l'historique
        // antérieur repartirait vide — soit exactement le défaut que B7 corrigeait.
        //
        // Trois précautions, héritées du contournement qu'elle remplace :
        //   - la jointure sur `receptions_fournisseur` assure l'intégrité
        //     référentielle, un mouvement dont la réception a disparu étant écarté ;
        //   - le filtre `type = 'entree'` écarte un éventuel mouvement de
        //     compensation rattaché à la même réception, qui deviendrait sinon une
        //     ligne fantôme ;
        //   - le COALESCE couvre `prix_achat_unitaire`, nullable sur les mouvements
        //     alors qu'il est obligatoire ici.
        DB::table('lignes_reception_fournisseur')->insertUsing(
            [
                'reception_fournisseur_id', 'produit_id', 'variante_id',
                'quantite', 'prix_achat_unitaire', 'created_at',
            ],
            DB::table('mouvements_stock')
                ->join(
                    'receptions_fournisseur',
                    'receptions_fournisseur.id',
                    '=',
                    'mouvements_stock.source_id'
                )
                ->where('mouvements_stock.source_type', 'reception_fournisseur')
                ->where('mouvements_stock.type', 'entree')
                ->orderBy('mouvements_stock.id')
                ->select([
                    'mouvements_stock.source_id',
                    'mouvements_stock.produit_id',
                    'mouvements_stock.variante_id',
                    'mouvements_stock.quantite',
                    DB::raw('COALESCE(mouvements_stock.prix_achat_unitaire, 0)'),
                    'mouvements_stock.created_at',
                ])
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('lignes_reception_fournisseur');
    }
};
