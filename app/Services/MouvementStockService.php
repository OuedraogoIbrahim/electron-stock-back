<?php

namespace App\Services;

use App\Exceptions\StockNegatifNonAutoriseException;
use App\Models\Configuration;
use App\Models\MouvementStock;
use App\Models\Stock;
use App\Models\StockLot;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Service centralisé pour tous les mouvements de stock.
 *
 * Gère les trois méthodes de valorisation : CMP, FIFO, LIFO.
 *
 * Règle d'or : les lots (stock_lots) sont TOUJOURS créés sur les entrées,
 * quelle que soit la méthode. Cela permet de basculer de méthode sans perdre
 * l'historique des lots.
 *
 * Résumé par type de mouvement :
 *
 *  entree     → créer un lot + recalcul CMP (= moyenne pondérée des lots restants)
 *  sortie     → consommer les lots (ordre = méthode) + recalcul CMP restant
 *  transfert  → sortie sur source + entrée (nouveau lot) sur destination
 *  ajustement → positif = comme entrée / négatif = comme sortie
 *
 * Champ cout_moyen_pondere_apres sur le mouvement :
 *  - entree     : nouveau CMP après l'entrée
 *  - sortie CMP : CMP avant la sortie (coût unitaire de la sortie)
 *  - sortie FIFO/LIFO : coût unitaire moyen des lots effectivement consommés
 */
class MouvementStockService
{
    /**
     * Point d'entrée unique. Exécute le mouvement dans une transaction atomique.
     */
    public function appliquer(array $data): MouvementStock
    {
        return DB::transaction(function () use ($data) {

            $methode = $this->getMethode($data['entreprise_id']);

            // ── Ligne de stock source ─────────────────────────────────────────
            $stock = $this->getOrCreateStockLine(
                $data['produit_id'],
                $data['variante_id'] ?? null,
                $data['entrepot_id']
            );

            // Verrouillage pessimiste : deux mouvements simultanés s'enchaînent
            $stock = Stock::where('id', $stock->id)->lockForUpdate()->first();

            $etatAvant = ['source' => $stock->only(['quantite', 'cout_moyen_pondere'])];
            $delta = MouvementStock::deltaQuantite($data['type'], $data['quantite'], $data['sens'] ?? null);

            $nouvelleQuantite = $stock->quantite + $delta;
            if ($nouvelleQuantite < 0 && ($data['exiger_stock_disponible'] ?? false)) {
                throw ValidationException::withMessages(['lignes' => 'Le stock disponible dans l’entrepôt est insuffisant pour ce retour.']);
            }
            $this->verifierStockNegatifAutorise($nouvelleQuantite, $data['entreprise_id']);

            // ── Traitement du mouvement ───────────────────────────────────────
            [$cmpApres, $lotCree] = $this->traiterMouvement($data, $stock, $delta, $methode);

            // ── Mise à jour du stock ──────────────────────────────────────────
            $stock->increment('quantite', $delta);

            // Recalcul du CMP de la ligne stock depuis les lots restants
            $nouveauCmpStock = $this->recalculerCmpDepuisLots(
                $data['produit_id'],
                $data['variante_id'] ?? null,
                $data['entrepot_id']
            );
            $stock->fresh()->update(['cout_moyen_pondere' => $nouveauCmpStock]);

            // ── Transfert : entrée sur la destination ─────────────────────────
            if ($data['type'] === 'transfert') {
                $etatAvant['destination'] = $this->appliquerEntreeTransfert($data, $cmpApres);
            }

            // ── Création du mouvement ─────────────────────────────────────────
            $mouvement = MouvementStock::create([
                'entreprise_id'            => $data['entreprise_id'],
                'id_local'                 => $data['id_local'] ?? null,
                'produit_id'               => $data['produit_id'],
                'variante_id'              => $data['variante_id'] ?? null,
                'entrepot_id'              => $data['entrepot_id'],
                'entrepot_destination_id'  => $data['entrepot_destination_id'] ?? null,
                'type'                     => $data['type'],
                'quantite'                 => $data['quantite'],
                'sens'                     => $data['sens'] ?? null,
                'prix_achat_unitaire'      => $data['prix_achat_unitaire'] ?? null,
                'cout_moyen_pondere_apres' => $cmpApres,
                'etat_stock_avant'        => $etatAvant,
                'motif'                    => $data['motif'] ?? null,
                'source_type'              => $data['source_type'] ?? 'manuel',
                'source_id'                => $data['source_id'] ?? null,
                'user_id'                  => $data['user_id'],
            ]);

            // Lier le lot au mouvement créé (l'id n'était pas connu à la création du lot)
            if ($lotCree) {
                $lotCree->update(['mouvement_id' => $mouvement->id]);
            }

            return $mouvement;
        });
    }

    // ──────────────────────────────────────────────────────────────────────────
    // LOGIQUE PAR TYPE DE MOUVEMENT
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Traite un mouvement et retourne [cmpApres, lotCree|null].
     *
     * cmpApres = valeur à stocker dans mouvements_stock.cout_moyen_pondere_apres
     * lotCree  = instance StockLot si un lot a été créé (pour y lier le mouvement_id)
     */
    private function traiterMouvement(array $data, Stock $stock, int $delta, string $methode): array
    {
        if ($delta > 0) {
            return $this->traiterEntree($data, $stock);
        }

        if ($delta < 0) {
            return $this->traiterSortie($data, $stock, abs($delta), $methode);
        }

        // Delta = 0 (cas théorique : ajustement à 0)
        return [(float) $stock->cout_moyen_pondere, null];
    }

    /**
     * Traite une entrée (achat, réception, ajustement positif, début de transfert destination).
     * Crée toujours un lot dans stock_lots.
     */
    private function traiterEntree(array $data, Stock $stock): array
    {
        // Prix unitaire : fourni OU CMP actuel (jamais 0 si du stock existe)
        $prixAchat = !empty($data['prix_achat_unitaire'])
            ? (float) $data['prix_achat_unitaire']
            : (float) max($stock->cout_moyen_pondere, 0);

        // Créer le lot (mouvement_id sera mis à jour après la création du mouvement)
        $lot = StockLot::create([
            'entreprise_id'       => $data['entreprise_id'],
            'mouvement_id'        => null,
            'produit_id'          => $data['produit_id'],
            'variante_id'         => $data['variante_id'] ?? null,
            'entrepot_id'         => $data['entrepot_id'],
            'quantite_initiale'   => $data['quantite'],
            'quantite_restante'   => $data['quantite'],
            'prix_achat_unitaire' => $prixAchat,
            'created_at'          => now(),
        ]);

        // Nouveau CMP = formule pondérée tenant compte du nouveau lot
        $cmpApres = $this->calculerCMP(
            $stock->quantite,
            (float) $stock->cout_moyen_pondere,
            $data['quantite'],
            $prixAchat
        );

        return [$cmpApres, $lot];
    }

    /**
     * Traite une sortie (vente, consommation, ajustement négatif, départ de transfert).
     * Consomme les lots selon la méthode (FIFO/LIFO pour le coût ; toujours FIFO pour le
     * tracking des quantités en mode CMP afin de maintenir les lots cohérents).
     *
     * Si `lot_id` est présent dans $data, on bypasse la méthode globale et on cible
     * uniquement ce lot spécifique.
     */
    private function traiterSortie(array $data, Stock $stock, int $quantiteASortir, string $methode): array
    {
        // ── Bypass : lot spécifique sélectionné par l'utilisateur ────────────────
        if (! empty($data['lot_id'])) {
            $coutUnitaire = $this->consommerLotSpecifique(
                $data['entreprise_id'],
                (int) $data['lot_id'],
                $data['produit_id'],
                $data['variante_id'] ?? null,
                $data['entrepot_id'],
                $quantiteASortir
            );
            return [$coutUnitaire, null];
        }

        // En mode CMP, on consomme les lots en FIFO pour garder les quantités justes
        // mais le coût de la sortie est le CMP global (pas le prix des lots consommés)
        $ordreConsommation = ($methode === 'LIFO') ? 'desc' : 'asc';

        $resultat = $this->consommerLots(
            $data['entreprise_id'],
            $data['produit_id'],
            $data['variante_id'] ?? null,
            $data['entrepot_id'],
            $quantiteASortir,
            $ordreConsommation
        );

        // Coût de la sortie selon la méthode
        if ($methode === 'CMP') {
            // CMP mode : coût = CMP global actuel (indépendant des lots)
            $cmpApres = (float) $stock->cout_moyen_pondere;
        } else {
            // FIFO / LIFO : coût = coût réel des lots consommés
            $cmpApres = $quantiteASortir > 0
                ? $resultat['cout_total'] / $quantiteASortir
                : 0.0;
        }

        return [$cmpApres, null];
    }

    /**
     * Consomme les lots dans l'ordre indiqué et retourne le coût total consommé.
     * Modifie les quantite_restante des lots affectés en base.
     */
    private function consommerLots(
        int    $entrepriseId,
        int    $produitId,
        ?int   $varianteId,
        int    $entrepotId,
        int    $quantiteASortir,
        string $ordre // 'asc' pour FIFO, 'desc' pour LIFO
    ): array {
        $lots = StockLot::where('entreprise_id', $entrepriseId)
            ->where('produit_id', $produitId)
            ->where(function ($q) use ($varianteId) {
                $varianteId
                    ? $q->where('variante_id', $varianteId)
                    : $q->whereNull('variante_id');
            })
            ->where('entrepot_id', $entrepotId)
            ->where('quantite_restante', '>', 0)
            ->orderBy('created_at', $ordre)
            ->lockForUpdate()
            ->get();

        $coutTotal      = 0.0;
        $restantASortir = $quantiteASortir;

        foreach ($lots as $lot) {
            if ($restantASortir <= 0) break;

            $consomme = min($lot->quantite_restante, $restantASortir);
            $coutTotal += $consomme * (float) $lot->prix_achat_unitaire;

            $lot->decrement('quantite_restante', $consomme);
            $restantASortir -= $consomme;
        }

        // Si stock négatif autorisé et lots épuisés, on s'arrête ici
        // (le stock sera négatif mais sans lot négatif créé)

        return ['cout_total' => $coutTotal];
    }

    /**
     * Consomme un lot spécifique sélectionné manuellement par l'utilisateur.
     *
     * Sécurité : on vérifie que le lot appartient bien à la même entreprise,
     * au même produit, variante et entrepôt pour éviter toute manipulation.
     *
     * @throws \Illuminate\Validation\ValidationException si le lot est insuffisant ou incohérent
     */
    private function consommerLotSpecifique(
        int  $entrepriseId,
        int  $lotId,
        int  $produitId,
        ?int $varianteId,
        int  $entrepotId,
        int  $quantiteASortir
    ): float {
        $lot = StockLot::where('id', $lotId)
            ->where('entreprise_id', $entrepriseId)
            ->where('produit_id', $produitId)
            ->where(function ($q) use ($varianteId) {
                $varianteId
                    ? $q->where('variante_id', $varianteId)
                    : $q->whereNull('variante_id');
            })
            ->where('entrepot_id', $entrepotId)
            ->lockForUpdate()
            ->first();

        // Vérifier que le lot existe et appartient bien à ce produit/entrepôt/entreprise
        if (! $lot) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'lot_id' => 'Le lot sélectionné n\'appartient pas à ce produit ou cet entrepôt.',
            ]);
        }

        // Vérifier que la quantité disponible est suffisante
        if ($lot->quantite_restante < $quantiteASortir) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'quantite' => "La quantité demandée ({$quantiteASortir}) dépasse la quantité disponible dans ce lot ({$lot->quantite_restante}).",
            ]);
        }

        $lot->decrement('quantite_restante', $quantiteASortir);

        // Retourner le coût unitaire réel de ce lot
        return (float) $lot->prix_achat_unitaire;
    }

    /**
     * Crée un lot et incrémente le stock sur l'entrepôt de destination d'un transfert.
     */
    private function appliquerEntreeTransfert(array $data, float $cmpOrigine): array
    {
        $stockDest = $this->getOrCreateStockLine(
            $data['produit_id'],
            $data['variante_id'] ?? null,
            $data['entrepot_destination_id']
        );
        $stockDest = Stock::where('id', $stockDest->id)->lockForUpdate()->first();
        $etatAvant = $stockDest->only(['quantite', 'cout_moyen_pondere']);

        // Créer un lot sur la destination (le lot "voyage" avec le coût source)
        StockLot::create([
            'entreprise_id'       => $data['entreprise_id'],
            'mouvement_id'        => null,
            'produit_id'          => $data['produit_id'],
            'variante_id'         => $data['variante_id'] ?? null,
            'entrepot_id'         => $data['entrepot_destination_id'],
            'quantite_initiale'   => $data['quantite'],
            'quantite_restante'   => $data['quantite'],
            'prix_achat_unitaire' => $cmpOrigine,
            'created_at'          => now(),
        ]);

        $stockDest->increment('quantite', $data['quantite']);

        // Recalcul CMP destination depuis ses lots
        $nouveauCmp = $this->recalculerCmpDepuisLots(
            $data['produit_id'],
            $data['variante_id'] ?? null,
            $data['entrepot_destination_id']
        );
        $stockDest->fresh()->update(['cout_moyen_pondere' => $nouveauCmp]);

        return $etatAvant;
    }

    // ──────────────────────────────────────────────────────────────────────────
    // CALCULS
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Calcule le CMP pondéré à partir des lots restants en stock.
     *
     * CMP = SUM(quantite_restante × prix) / SUM(quantite_restante)
     * Retourne 0 si aucun lot n'a de quantité restante.
     */
    private function recalculerCmpDepuisLots(int $produitId, ?int $varianteId, int $entrepotId): float
    {
        $cmp = StockLot::where('produit_id', $produitId)
            ->where(function ($q) use ($varianteId) {
                $varianteId
                    ? $q->where('variante_id', $varianteId)
                    : $q->whereNull('variante_id');
            })
            ->where('entrepot_id', $entrepotId)
            ->where('quantite_restante', '>', 0)
            ->selectRaw('SUM(quantite_restante * prix_achat_unitaire) / NULLIF(SUM(quantite_restante), 0) AS cmp')
            ->value('cmp');

        return (float) ($cmp ?? 0);
    }

    /**
     * Formule CMP classique (utilisée uniquement pour le champ cmpApres sur les entrées).
     *
     * CMP = (ancienCMP × ancienneQte + prixEntree × qteEntree) / nouvelleQte
     */
    private function calculerCMP(int $ancienneQte, float $ancienCMP, int $qteEntree, float $prixEntree): float
    {
        $nouvelleQte = $ancienneQte + $qteEntree;
        if ($nouvelleQte <= 0) {
            return $prixEntree;
        }
        return (($ancienCMP * $ancienneQte) + ($prixEntree * $qteEntree)) / $nouvelleQte;
    }

    // ──────────────────────────────────────────────────────────────────────────
    // HELPERS
    // ──────────────────────────────────────────────────────────────────────────

    /** Lit la méthode de valorisation depuis la configuration de l'entreprise. */
    private function getMethode(int $entrepriseId): string
    {
        return Configuration::where('entreprise_id', $entrepriseId)
                ->value('methode_valorisation_stock') ?? 'CMP';
    }

    /** Lève une exception si le stock deviendrait négatif et que ce n'est pas autorisé. */
    private function verifierStockNegatifAutorise(int $nouvelleQuantite, int $entrepriseId): void
    {
        if ($nouvelleQuantite < 0) {
            $autorise = Configuration::where('entreprise_id', $entrepriseId)
                ->value('autoriser_stock_negatif');

            if (! $autorise) {
                throw new StockNegatifNonAutoriseException();
            }
        }
    }

    /** Récupère ou crée la ligne de stock pour un triplet produit/variante/entrepôt. */
    private function getOrCreateStockLine(int $produitId, ?int $varianteId, int $entrepotId): Stock
    {
        return Stock::firstOrCreate(
            [
                'produit_id'  => $produitId,
                'variante_id' => $varianteId,
                'entrepot_id' => $entrepotId,
            ],
            [
                'quantite'           => 0,
                'cout_moyen_pondere' => 0,
            ]
        );
    }
}
