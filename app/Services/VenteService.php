<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Configuration;
use App\Models\LigneVente;
use App\Models\PaiementVente;
use App\Models\Produit;
use App\Models\SessionCaisse;
use App\Models\Stock;
use App\Models\Vente;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VenteService
{
    public function __construct(
        private MouvementStockService $mouvementService,
        private NumerotationService $numerotation,
        private TresorerieService $tresorerieService,
    ) {}

    public function creer(array $data): Vente
    {
        return DB::transaction(function () use ($data) {
            $this->verifierSessionCaisse($data);
            $calcul = $this->calculerTotauxVente($data);
            $this->verifierCreditClient($data, $calcul['total_ttc']);

            $lignesAPersister = [];
            foreach ($calcul['lignes'] as $ligne) {
                $stock = Stock::where('produit_id', $ligne['produit_id'])
                    ->where('variante_id', $ligne['variante_id'] ?? null)
                    ->where('entrepot_id', $data['entrepot_id'])
                    ->first();

                $lignesAPersister[] = array_merge($ligne, [
                    'cout_moyen_pondere_snapshot' => $stock->cout_moyen_pondere ?? 0,
                ]);
            }

            $numero = $this->numerotation->suivant($data['entreprise_id'], 'vente');

            $vente = Vente::create([
                'entreprise_id'         => $data['entreprise_id'],
                'id_local'              => $data['id_local'] ?? null,
                'entrepot_id'           => $data['entrepot_id'],
                'client_id'             => $data['client_id'] ?? null,
                'session_caisse_id'     => $data['session_caisse_id'] ?? null,
                'numero'                => $numero,
                'type'                  => 'vente',
                'statut'                => 'validee',
                'sous_total'            => $calcul['sous_total'],
                'remise_globale_type'   => $data['remise_globale_type'] ?? null,
                'remise_globale_valeur' => $data['remise_globale_valeur'] ?? null,
                'total_ht'              => $calcul['total_ht'],
                'tva_montant'           => $calcul['tva_montant'],
                'total'                 => $calcul['total_ttc'],
                'statut_paiement'       => 'impayee',
                'montant_paye'          => 0,
                'user_id'               => $data['user_id'],
                'created_at'            => now(),
            ]);

            foreach ($lignesAPersister as $ligne) {
                LigneVente::create([
                    'vente_id'                    => $vente->id,
                    'produit_id'                  => $ligne['produit_id'],
                    'variante_id'                 => $ligne['variante_id'] ?? null,
                    'quantite'                    => $ligne['quantite'],
                    'prix_unitaire'               => $ligne['prix_unitaire'],
                    'remise_type'                 => $ligne['remise_type'] ?? null,
                    'remise_valeur'               => $ligne['remise_valeur'] ?? null,
                    'total_ligne'                 => $ligne['total_ligne'],
                    'taux_tva'                    => $ligne['taux_tva'],
                    'tva_montant'                 => $ligne['tva_montant'],
                    'cout_moyen_pondere_snapshot' => $ligne['cout_moyen_pondere_snapshot'],
                    'created_at'                  => now(),
                ]);

                $this->mouvementService->appliquer([
                    'entreprise_id' => $data['entreprise_id'],
                    'produit_id'    => $ligne['produit_id'],
                    'variante_id'   => $ligne['variante_id'] ?? null,
                    'entrepot_id'   => $data['entrepot_id'],
                    'type'          => 'sortie',
                    'quantite'      => $ligne['quantite'],
                    'lot_id'        => $ligne['lot_id'] ?? null,
                    'motif'         => "Vente {$numero}",
                    'source_type'   => 'vente',
                    'source_id'     => $vente->id,
                    'user_id'       => $data['user_id'],
                ]);
            }

            foreach ($data['paiements'] ?? [] as $paiement) {
                $this->enregistrerPaiement($vente, array_merge($paiement, [
                    'user_id' => $data['user_id'],
                ]));
            }

            $this->recalculerStatutPaiement($vente);

            return $vente->fresh(['lignes', 'paiements', 'client', 'entrepot', 'user']);
        });
    }

    public function creerAvoir(Vente $venteOrigine, array $lignesRetour, int $userId): Vente
    {
        if ($venteOrigine->type !== 'vente') {
            throw ValidationException::withMessages([
                'vente' => ['Un avoir ne peut être créé que sur une vente d\'origine.'],
            ]);
        }

        return DB::transaction(function () use ($venteOrigine, $lignesRetour, $userId) {
            $numero = $this->numerotation->suivant($venteOrigine->entreprise_id, 'avoir');

            $lignesAPersister = [];
            $sousTotalHT = 0.0;
            $tvaTotale = 0.0;

            foreach ($lignesRetour as $ligne) {
                $ligneOrigine = $venteOrigine->lignes
                    ->where('produit_id', $ligne['produit_id'])
                    ->where('variante_id', $ligne['variante_id'] ?? null)
                    ->first();

                $totalLigne = round($ligne['quantite'] * $ligne['prix_unitaire'], 2);
                $tauxTva = (float) ($ligneOrigine?->taux_tva ?? 0);
                $tvaLigne = $tauxTva > 0 ? round($totalLigne * ($tauxTva / 100), 2) : 0.0;

                $sousTotalHT += $totalLigne;
                $tvaTotale += $tvaLigne;

                $lignesAPersister[] = array_merge($ligne, [
                    'total_ligne' => $totalLigne,
                    'taux_tva'    => $tauxTva,
                    'tva_montant' => $tvaLigne,
                ]);
            }

            $totalTTC = round($sousTotalHT + $tvaTotale, 2);

            $avoir = Vente::create([
                'entreprise_id'     => $venteOrigine->entreprise_id,
                'entrepot_id'       => $venteOrigine->entrepot_id,
                'client_id'         => $venteOrigine->client_id,
                'numero'            => $numero,
                'type'              => 'avoir',
                'vente_origine_id'  => $venteOrigine->id,
                'statut'            => 'validee',
                'sous_total'        => $sousTotalHT,
                'total_ht'          => $sousTotalHT,
                'tva_montant'       => round($tvaTotale, 2),
                'total'             => $totalTTC,
                'statut_paiement'   => 'payee',
                'montant_paye'      => $totalTTC,
                'user_id'           => $userId,
                'created_at'        => now(),
            ]);

            foreach ($lignesAPersister as $ligne) {
                $ligneOrigine = $venteOrigine->lignes
                    ->where('produit_id', $ligne['produit_id'])
                    ->where('variante_id', $ligne['variante_id'] ?? null)
                    ->first();

                $cmpSnapshot = $ligneOrigine?->cout_moyen_pondere_snapshot
                    ?? Stock::where('produit_id', $ligne['produit_id'])
                        ->where('variante_id', $ligne['variante_id'] ?? null)
                        ->where('entrepot_id', $venteOrigine->entrepot_id)
                        ->value('cout_moyen_pondere')
                    ?? 0;

                LigneVente::create([
                    'vente_id'                    => $avoir->id,
                    'produit_id'                  => $ligne['produit_id'],
                    'variante_id'                 => $ligne['variante_id'] ?? null,
                    'quantite'                    => $ligne['quantite'],
                    'prix_unitaire'               => $ligne['prix_unitaire'],
                    'total_ligne'                 => $ligne['total_ligne'],
                    'taux_tva'                    => $ligne['taux_tva'],
                    'tva_montant'                 => $ligne['tva_montant'],
                    'cout_moyen_pondere_snapshot' => $cmpSnapshot,
                    'created_at'                  => now(),
                ]);

                $this->mouvementService->appliquer([
                    'entreprise_id' => $venteOrigine->entreprise_id,
                    'produit_id'    => $ligne['produit_id'],
                    'variante_id'   => $ligne['variante_id'] ?? null,
                    'entrepot_id'   => $venteOrigine->entrepot_id,
                    'type'          => 'entree',
                    'quantite'      => $ligne['quantite'],
                    'motif'         => "Avoir {$numero} sur vente {$venteOrigine->numero}",
                    'source_type'   => 'vente',
                    'source_id'     => $avoir->id,
                    'user_id'       => $userId,
                ]);
            }

            if ((float) $venteOrigine->montant_paye > 0) {
                $modeOrigine = $venteOrigine->paiements()->where('mode_paiement', '!=', 'credit')->value('mode_paiement') ?? 'especes';
                $this->tresorerieService->enregistrerPourAvoirVente($avoir, $modeOrigine);
            }

            return $avoir->fresh(['lignes']);
        });
    }

    public function enregistrerPaiement(Vente $vente, array $paiementData): PaiementVente
    {
        $paiement = PaiementVente::create([
            'vente_id'       => $vente->id,
            'mode_paiement'  => $paiementData['mode_paiement'],
            'montant'        => $paiementData['montant'],
            'recu_de'        => $paiementData['recu_de'] ?? null,
            'rendu'          => $paiementData['rendu'] ?? null,
            'user_id'        => $paiementData['user_id'],
            'created_at'     => now(),
        ]);

        $this->recalculerStatutPaiement($vente);

        $this->tresorerieService->enregistrerPourPaiementVente(
            $vente,
            $paiement,
            isset($paiementData['compte_tresorerie_id']) ? (int) $paiementData['compte_tresorerie_id'] : null
        );

        return $paiement;
    }

    private function recalculerStatutPaiement(Vente $vente): void
    {
        $vente->refresh();
        $montantPaye = (float) $vente->paiements()->sum('montant');

        $statut = match (true) {
            $montantPaye >= (float) $vente->total => 'payee',
            $montantPaye > 0 => 'partielle',
            default => 'impayee',
        };

        Vente::where('id', $vente->id)->update([
            'montant_paye'      => $montantPaye,
            'statut_paiement'   => $statut,
        ]);
    }

    public function calculerTotalLigne(array $ligne): float
    {
        $brut = $ligne['quantite'] * $ligne['prix_unitaire'];

        if (empty($ligne['remise_type'])) {
            return round($brut, 2);
        }

        $total = $ligne['remise_type'] === 'pourcentage'
            ? $brut * (1 - $ligne['remise_valeur'] / 100)
            : max(0, $brut - $ligne['remise_valeur']);

        return round($total, 2);
    }

    public function appliquerRemiseGlobale(float $sousTotal, array $data): float
    {
        if (empty($data['remise_globale_type'])) {
            return round($sousTotal, 2);
        }

        $total = $data['remise_globale_type'] === 'pourcentage'
            ? $sousTotal * (1 - $data['remise_globale_valeur'] / 100)
            : max(0, $sousTotal - $data['remise_globale_valeur']);

        return round($total, 2);
    }

    private function verifierSessionCaisse(array $data): void
    {
        $config = Configuration::where('entreprise_id', $data['entreprise_id'])->first();

        if (!$config?->sessions_caisse_obligatoires) {
            return;
        }

        $sessionId = $data['session_caisse_id'] ?? null;

        if (!$sessionId) {
            throw ValidationException::withMessages([
                'session_caisse_id' => ['Une session de caisse ouverte est obligatoire pour enregistrer une vente.'],
            ]);
        }

        $session = SessionCaisse::where('entreprise_id', $data['entreprise_id'])
            ->where('id', $sessionId)
            ->where('entrepot_id', $data['entrepot_id'])
            ->where('statut', 'ouverte')
            ->first();

        if (!$session) {
            throw ValidationException::withMessages([
                'session_caisse_id' => ['Aucune session de caisse ouverte pour cet entrepôt.'],
            ]);
        }
    }

    /**
     * Calcule sous-total HT, remise globale, TVA par ligne selon Configuration/Produit, et total TTC.
     */
    private function calculerTotauxVente(array $data): array
    {
        $config     = Configuration::where('entreprise_id', $data['entreprise_id'])->first();
        $tvaActivee = (bool) ($config?->tva_activee ?? false);
        $tauxDefaut = (float) ($config?->taux_tva_defaut ?? 18.0);

        $produitIds = collect($data['lignes'])->pluck('produit_id')->unique()->all();
        $produitsTaux = $tvaActivee
            ? Produit::where('entreprise_id', $data['entreprise_id'])
                ->whereIn('id', $produitIds)
                ->pluck('taux_tva', 'id')
            : collect();

        $sousTotal = 0.0;
        $lignesCalc = [];

        foreach ($data['lignes'] as $ligne) {
            $totalLigne = $this->calculerTotalLigne($ligne);
            $sousTotal += $totalLigne;

            $tauxLigne = 0.0;
            if ($tvaActivee) {
                if (array_key_exists('taux_tva', $ligne) && $ligne['taux_tva'] !== null) {
                    $tauxLigne = (float) $ligne['taux_tva'];
                } else {
                    $tauxProduit = $produitsTaux->get($ligne['produit_id']);
                    $tauxLigne = $tauxProduit !== null ? (float) $tauxProduit : $tauxDefaut;
                }
            }

            $lignesCalc[] = array_merge($ligne, [
                'total_ligne' => $totalLigne,
                'taux_tva'    => $tauxLigne,
            ]);
        }

        $totalHT = $this->appliquerRemiseGlobale($sousTotal, $data);
        $ratio = $sousTotal > 0 ? ($totalHT / $sousTotal) : 1.0;

        $tvaMontant = 0.0;
        foreach ($lignesCalc as &$l) {
            $tvaLigne = $tvaActivee && $l['taux_tva'] > 0
                ? round(($l['total_ligne'] * $ratio) * ($l['taux_tva'] / 100), 2)
                : 0.0;
            $l['tva_montant'] = $tvaLigne;
            $tvaMontant += $tvaLigne;
        }
        unset($l);

        $tvaMontant = round($tvaMontant, 2);

        return [
            'sous_total'  => round($sousTotal, 2),
            'total_ht'    => round($totalHT, 2),
            'tva_montant' => $tvaMontant,
            'total_ttc'   => round($totalHT + $tvaMontant, 2),
            'lignes'      => $lignesCalc,
        ];
    }

    private function verifierCreditClient(array $data, float $totalVente): void
    {
        if (empty($data['client_id'])) {
            return;
        }

        $client = Client::where('entreprise_id', $data['entreprise_id'])
            ->find($data['client_id']);

        if (!$client || $client->limite_credit === null) {
            return;
        }

        $montantPaye = collect($data['paiements'] ?? [])->sum('montant');
        $resteDu = max(0, $totalVente - $montantPaye);

        if ($resteDu <= 0) {
            return;
        }

        $creanceActuelle = (float) Vente::where('client_id', $client->id)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereIn('statut_paiement', ['impayee', 'partielle'])
            ->selectRaw('COALESCE(SUM(total - montant_paye), 0) as creance')
            ->value('creance');

        if ($creanceActuelle + $resteDu > (float) $client->limite_credit) {
            throw ValidationException::withMessages([
                'client_id' => ['La limite de crédit du client serait dépassée.'],
            ]);
        }
    }
}
