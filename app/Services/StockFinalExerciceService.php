<?php

namespace App\Services;

use App\Models\ExerciceComptable;
use App\Models\MouvementStock;
use Illuminate\Support\Facades\DB;

class StockFinalExerciceService
{
    public function proposer(ExerciceComptable $exercice, string $devise): array
    {
        $entrepriseId = $exercice->entreprise_id;
        $borne = $exercice->date_fin->addDay()->toDateTimeString();
        $changements = $this->mouvementsDepuis($entrepriseId, $borne);
        $stocks = DB::table('stocks as s')
            ->join('produits as p', 'p.id', '=', 's.produit_id')
            ->join('entrepots as e', 'e.id', '=', 's.entrepot_id')
            ->leftJoin('variantes_produits as v', 'v.id', '=', 's.variante_id')
            ->where('p.entreprise_id', $entrepriseId)->where('e.entreprise_id', $entrepriseId)
            ->select('s.*', 'p.nom as produit', 'v.nom as variante', 'e.nom as entrepot')
            ->orderBy('s.id')->cursor();

        $centimes = 0;
        $nombreAlertes = 0;
        $exemples = [];
        foreach ($stocks as $stock) {
            $cle = $this->cleLigne($stock->produit_id, $stock->variante_id, $stock->entrepot_id);
            [$quantite, $valeur, $motif] = $this->valoriserLigne($stock, $changements[$cle] ?? null, $borne);
            unset($changements[$cle]);
            $centimes += $valeur;
            if ($motif !== null) {
                $nombreAlertes++;
                if (count($exemples) < 10) {
                    $exemples[] = [
                        'ligne' => implode(' · ', array_filter([$stock->produit, $stock->variante, $stock->entrepot])),
                        'quantite' => $quantite,
                        'motif' => $motif,
                    ];
                }
            }
        }
        foreach (array_keys($changements) as $cle) {
            $nombreAlertes++;
            if (count($exemples) < 10) {
                [$produit, , $entrepot] = explode(':', $cle);
                $exemples[] = [
                    'ligne' => "Produit #{$produit} · Entrepôt #{$entrepot}",
                    'quantite' => null,
                    'motif' => 'Ligne de stock introuvable.',
                ];
            }
        }

        return [
            'date' => $exercice->date_fin->toDateString(),
            'devise' => $devise,
            'montant' => $nombreAlertes === 0 ? number_format($centimes / 100, 2, '.', '') : null,
            'nombre_alertes' => $nombreAlertes,
            'exemples' => $exemples,
        ];
    }

    private function mouvementsDepuis(int $entrepriseId, string $borne): array
    {
        $mouvements = MouvementStock::where('entreprise_id', $entrepriseId)
            ->where('created_at', '>=', $borne)
            ->orderBy('created_at')->orderBy('id')
            ->cursor(['id', 'produit_id', 'variante_id', 'entrepot_id', 'entrepot_destination_id', 'type', 'sens', 'quantite', 'etat_stock_avant']);

        $changements = [];
        foreach ($mouvements as $mouvement) {
            $delta = MouvementStock::deltaQuantite($mouvement->type, $mouvement->quantite, $mouvement->sens);
            $source = $this->cleLigne($mouvement->produit_id, $mouvement->variante_id, $mouvement->entrepot_id);
            $changements[$source] ??= ['delta' => 0, 'avant' => $mouvement->etat_stock_avant['source'] ?? null];
            $changements[$source]['delta'] += $delta;
            if ($mouvement->type === 'transfert' && $mouvement->entrepot_destination_id !== null) {
                $destination = $this->cleLigne($mouvement->produit_id, $mouvement->variante_id, $mouvement->entrepot_destination_id);
                $changements[$destination] ??= ['delta' => 0, 'avant' => $mouvement->etat_stock_avant['destination'] ?? null];
                $changements[$destination]['delta'] -= $delta;
            }
        }

        return $changements;
    }

    private function valoriserLigne(object $stock, ?array $changement, string $borne): array
    {
        $quantite = (int) $stock->quantite - ($changement['delta'] ?? 0);
        $avant = $changement['avant'] ?? null;
        if ($avant !== null && (int) $avant['quantite'] !== $quantite) {
            return [null, 0, 'Les quantités enregistrées ne concordent pas avec l’historique.'];
        }
        if ($quantite < 0) {
            return [$quantite, 0, 'Quantité négative à la date de clôture.'];
        }
        if ($changement === null && ($stock->updated_at === null || $stock->updated_at >= $borne)
            && ($quantite !== 0 || ($stock->created_at !== null && $stock->created_at < $borne))) {
            return [null, 0, 'État du stock à la date de clôture indisponible.'];
        }
        if ($quantite === 0) {
            return [0, 0, null];
        }
        if ($changement !== null && $avant === null) {
            return [$quantite, 0, 'Coût du stock à la date de clôture indisponible dans l’historique.'];
        }
        $coutEnregistre = $avant === null ? $stock->cout_moyen_pondere : $avant['cout_moyen_pondere'];
        $cout = (int) round((float) $coutEnregistre * 100);
        if ($cout <= 0) {
            return [$quantite, 0, 'Coût unitaire à vérifier.'];
        }

        return [$quantite, $quantite * $cout, null];
    }

    private function cleLigne(int $produit, ?int $variante, int $entrepot): string
    {
        return "{$produit}:{$variante}:{$entrepot}";
    }
}
