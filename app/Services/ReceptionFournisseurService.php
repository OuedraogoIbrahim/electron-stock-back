<?php

namespace App\Services;

use App\Models\ReceptionFournisseur;
use App\Models\LigneReceptionFournisseur;
use App\Models\PaiementDetteFournisseur;
use Illuminate\Support\Facades\DB;

class ReceptionFournisseurService
{
    public function __construct(private MouvementStockService $mouvementService) {}

    /**
     * Crée une réception complète : génère un mouvement 'entree' par ligne produit,
     * calcule le montant total, le tout en une seule transaction atomique.
     */
    public function creer(array $data): ReceptionFournisseur
    {
        return DB::transaction(function () use ($data) {

            $montantTotal = collect($data['lignes'])
                ->sum(fn($l) => $l['quantite'] * $l['prix_achat_unitaire']);
            
            // Soustraire la remise si présente
            $remise = $data['remise'] ?? 0;
            $montantTotalApresRemise = max(0, $montantTotal - $remise);

            $reception = ReceptionFournisseur::create([
                'entreprise_id' => $data['entreprise_id'],
                'id_local' => $data['id_local'] ?? null,
                'fournisseur_id' => $data['fournisseur_id'],
                'entrepot_id' => $data['entrepot_id'],
                'reference_facture' => $data['reference_facture'] ?? null,
                'remise' => $remise,
                'montant_total' => $montantTotalApresRemise,
                'statut_paiement' => 'impayee',
                'montant_paye' => 0,
                'user_id' => $data['user_id'],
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
        $paiement = PaiementDetteFournisseur::create([
            'reception_fournisseur_id' => $reception->id,
            ...$paiementData,
        ]);

        $this->recalculerStatutPaiement($reception);

        return $paiement;
    }

    private function recalculerStatutPaiement(ReceptionFournisseur $reception): void
    {
        $montantPaye = $reception->paiements()->sum('montant');

        $statut = match (true) {
            $montantPaye >= $reception->montant_total => 'payee',
            $montantPaye > 0 => 'partielle',
            default => 'impayee',
        };

        $reception->update(['montant_paye' => $montantPaye, 'statut_paiement' => $statut]);
    }
}
