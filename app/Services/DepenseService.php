<?php

namespace App\Services;

use App\Models\Depense;
use Illuminate\Support\Facades\DB;

class DepenseService
{
    public function __construct(
        private NumerotationService $numerotation,
        private TresorerieService $tresorerieService,
    ) {}

    /**
     * Crée une dépense de manière transactionnelle avec réservation de numéro séquentiel.
     */
    public function creer(array $data): Depense
    {
        return DB::transaction(function () use ($data) {
            $montantHt  = round((float) $data['montant_ht'], 2);
            $tvaMontant = round((float) ($data['tva_montant'] ?? 0), 2);
            $montantTtc = isset($data['montant_ttc'])
                ? round((float) $data['montant_ttc'], 2)
                : round($montantHt + $tvaMontant, 2);

            $numero = $this->numerotation->suivant((int) $data['entreprise_id'], 'depense');

            $depense = Depense::create([
                'entreprise_id'        => $data['entreprise_id'],
                'id_local'             => $data['id_local'] ?? null,
                'numero'               => $numero,
                'date_depense'         => $data['date_depense'],
                'categorie_depense_id' => $data['categorie_depense_id'],
                'fournisseur_id'       => $data['fournisseur_id'] ?? null,
                'libelle'              => $data['libelle'],
                'montant_ht'           => $montantHt,
                'tva_montant'          => $tvaMontant,
                'montant_ttc'          => $montantTtc,
                'mode_paiement'        => $data['mode_paiement'] ?? 'especes',
                'statut'               => $data['statut'] ?? 'validee',
                'notes'                => $data['notes'] ?? null,
                'user_id'              => $data['user_id'],
            ]);

            $this->tresorerieService->synchroniserPourDepense(
                $depense,
                isset($data['compte_tresorerie_id']) ? (int) $data['compte_tresorerie_id'] : null
            );

            return $depense->fresh(['categorie', 'fournisseur', 'user']);
        });
    }
}
