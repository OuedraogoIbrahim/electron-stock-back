<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Crée un lot amorce pour chaque ligne de stock existante ayant quantite > 0.
 *
 * Ces lots permettent de démarrer FIFO/LIFO immédiatement sur les données
 * historiques sans reconstruction de l'historique complet.
 *
 * prix_achat_unitaire = cout_moyen_pondere du stock au moment de la migration.
 * created_at = maintenant (les lots amorces seront consommés en premier en FIFO,
 * en dernier en LIFO si de nouveaux achats sont effectués avant eux).
 */
return new class extends Migration
{
    public function up(): void
    {
        $stocks = DB::table('stocks')
            ->join('produits', 'stocks.produit_id', '=', 'produits.id')
            ->select([
                'stocks.id',
                'stocks.produit_id',
                'stocks.variante_id',
                'stocks.entrepot_id',
                'stocks.quantite',
                'stocks.cout_moyen_pondere',
                'produits.entreprise_id',
            ])
            ->where('stocks.quantite', '>', 0)
            ->get();

        $now = now()->toDateTimeString();

        foreach ($stocks as $stock) {
            DB::table('stock_lots')->insert([
                'entreprise_id'       => $stock->entreprise_id,
                'mouvement_id'        => null,
                'produit_id'          => $stock->produit_id,
                'variante_id'         => $stock->variante_id,
                'entrepot_id'         => $stock->entrepot_id,
                'quantite_initiale'   => $stock->quantite,
                'quantite_restante'   => $stock->quantite,
                'prix_achat_unitaire' => $stock->cout_moyen_pondere ?? 0,
                'created_at'          => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Supprime uniquement les lots amorces (mouvement_id IS NULL)
        DB::table('stock_lots')->whereNull('mouvement_id')->delete();
    }
};
