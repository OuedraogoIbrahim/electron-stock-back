<?php

namespace App\Services;

use App\Models\Configuration;
use App\Models\LigneReceptionFournisseur;
use App\Models\PaiementDetteFournisseur;
use App\Models\Produit;
use App\Models\ReceptionFournisseur;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReceptionFournisseurService
{
    public function __construct(
        private MouvementStockService $mouvementService,
        private TresorerieService $tresorerieService,
    ) {}

    /**
     * Crée une réception complète : génère un mouvement 'entree' par ligne produit,
     * calcule le montant HT, TVA (si activée) et TTC, le tout en une seule transaction atomique.
     */
    public function creer(array $data): ReceptionFournisseur
    {
        return DB::transaction(function () use ($data) {
            $config     = Configuration::where('entreprise_id', $data['entreprise_id'])->first();
            $tvaActivee = (bool) ($config?->tva_activee ?? false);
            $tauxDefaut = (float) ($config?->taux_tva_defaut ?? 18.0);

            $montantBrut = collect($data['lignes'])
                ->sum(fn($l) => $l['quantite'] * $l['prix_achat_unitaire']);

            $remise  = (float) ($data['remise'] ?? 0);
            $totalHT = max(0, round($montantBrut - $remise, 2));

            $tvaMontant = 0.0;
            $tauxAppliques = null;
            if ($tvaActivee) {
                $montantSaisi = isset($data['tva_montant']) ? round((float) $data['tva_montant'], 2) : null;
                $lignes = collect($data['lignes']);
                $montantCalcule = 0.0;
                // Un montant saisi seul ne documente pas la répartition des taux sur les lignes.
                if ($montantSaisi === null || $lignes->every(fn ($ligne) => isset($ligne['taux_tva']))) {
                    $produitIds = $lignes->whereNull('taux_tva')->pluck('produit_id')->unique()->all();
                    $produitsTaux = Produit::where('entreprise_id', $data['entreprise_id'])
                        ->whereIn('id', $produitIds)
                        ->pluck('taux_tva', 'id');

                    $ratio = $montantBrut > 0 ? ($totalHT / $montantBrut) : 1.0;
                    $tauxParLigne = [];
                    foreach ($lignes as $ligne) {
                        $taux = (float) ($ligne['taux_tva'] ?? $produitsTaux->get($ligne['produit_id']) ?? $tauxDefaut);
                        $tvaLigne = $ligne['quantite'] * $ligne['prix_achat_unitaire'] * $ratio * ($taux / 100);
                        $montantCalcule += $tvaLigne;
                        if ($tvaLigne > 0) {
                            $tauxParLigne[] = $taux;
                        }
                    }
                    $montantCalcule = round($montantCalcule, 2);
                    if ($montantCalcule > 0 && ($montantSaisi === null || $montantSaisi === $montantCalcule)) {
                        $tauxAppliques = array_values(array_unique($tauxParLigne, SORT_NUMERIC));
                        sort($tauxAppliques, SORT_NUMERIC);
                    }
                }
                $tvaMontant = $montantSaisi ?? $montantCalcule;
            }

            $montantTotalTTC = round($totalHT + $tvaMontant, 2);

            $reception = ReceptionFournisseur::create([
                'entreprise_id'     => $data['entreprise_id'],
                'id_local'          => $data['id_local'] ?? null,
                'fournisseur_id'    => $data['fournisseur_id'],
                'entrepot_id'       => $data['entrepot_id'],
                'reference_facture' => $data['reference_facture'] ?? null,
                'remise'            => $remise,
                'total_ht'          => $totalHT,
                'tva_montant'       => $tvaMontant,
                'taux_tva_appliques' => $tauxAppliques,
                'montant_total'     => $montantTotalTTC,
                'statut_paiement'   => 'impayee',
                'montant_paye'      => 0,
                'user_id'           => $data['user_id'],
            ]);

            foreach ($data['lignes'] as $ligne) {
                // Le détail de la ligne est désormais persisté (B7). Il ne se
                // déduisait jusqu'ici que du mouvement de stock produit
                // ci-dessous, ce que l'export devait reconstituer et qui
                // divergeait dès qu'un second mouvement se rattachait à la même
                // réception. Écrit dans la même transaction : si la valorisation
                // échoue, la ligne n'existe pas davantage que le mouvement.
                LigneReceptionFournisseur::create([
                    'reception_fournisseur_id' => $reception->id,
                    'produit_id'               => $ligne['produit_id'],
                    'variante_id'              => $ligne['variante_id'] ?? null,
                    'quantite'                 => $ligne['quantite'],
                    'prix_achat_unitaire'      => $ligne['prix_achat_unitaire'],
                ]);

                $this->mouvementService->appliquer([
                    'entreprise_id' => $data['entreprise_id'],
                    'produit_id' => $ligne['produit_id'],
                    'variante_id' => $ligne['variante_id'] ?? null,
                    'entrepot_id' => $data['entrepot_id'],
                    'type' => 'entree',
                    'quantite' => $ligne['quantite'],
                    'prix_achat_unitaire' => $ligne['prix_achat_unitaire'],
                    'motif' => "Réception fournisseur" . (isset($data['reference_facture']) ? " - {$data['reference_facture']}" : ''),
                    'source_type' => 'reception_fournisseur',
                    'source_id' => $reception->id,
                    'user_id' => $data['user_id'],
                ]);
            }

            return $reception->fresh();
        });
    }

    public function enregistrerPaiement(ReceptionFournisseur $reception, array $paiementData): PaiementDetteFournisseur
    {
        return DB::transaction(function () use ($reception, $paiementData) {
            $reception = ReceptionFournisseur::where('entreprise_id', $reception->entreprise_id)
                ->lockForUpdate()->findOrFail($reception->id);
            if ($paiementData['montant'] > $reception->montant_restant) {
                throw ValidationException::withMessages(['montant' => 'Le paiement dépasse le reste à payer après les avoirs. Montant maximum : '.$reception->montant_restant]);
            }
            $paiement = PaiementDetteFournisseur::create([
                'reception_fournisseur_id' => $reception->id,
                ...$paiementData,
            ]);
            $reception->mettreAJourReglement(['montant_paye' => $reception->paiements()->sum('montant')]);

            $this->tresorerieService->enregistrerPourPaiementReception(
                $reception,
                $paiement,
                isset($paiementData['compte_tresorerie_id']) ? (int) $paiementData['compte_tresorerie_id'] : null
            );

            return $paiement;
        }, 3);
    }
}
