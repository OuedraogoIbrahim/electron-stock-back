<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Configuration;
use App\Models\LigneVente;
use App\Models\PaiementVente;
use App\Models\SessionCaisse;
use App\Models\Stock;
use App\Models\Vente;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VenteService
{
    public function __construct(private MouvementStockService $mouvementService) {}

    public function creer(array $data): Vente
    {
        return DB::transaction(function () use ($data) {
            $this->verifierSessionCaisse($data);
            $this->verifierCreditClient($data);

            $sousTotal = 0;
            $lignesAPersister = [];

            foreach ($data['lignes'] as $ligne) {
                $totalLigne = $this->calculerTotalLigne($ligne);
                $sousTotal += $totalLigne;

                $stock = Stock::where('produit_id', $ligne['produit_id'])
                    ->where('variante_id', $ligne['variante_id'] ?? null)
                    ->where('entrepot_id', $data['entrepot_id'])
                    ->first();

                $lignesAPersister[] = array_merge($ligne, [
                    'total_ligne'                 => $totalLigne,
                    'cout_moyen_pondere_snapshot' => $stock->cout_moyen_pondere ?? 0,
                ]);
            }

            $total = $this->appliquerRemiseGlobale($sousTotal, $data);
            $numero = $this->genererNumero($data['entreprise_id']);

            $vente = Vente::create([
                'entreprise_id'         => $data['entreprise_id'],
                'entrepot_id'           => $data['entrepot_id'],
                'client_id'             => $data['client_id'] ?? null,
                'session_caisse_id'     => $data['session_caisse_id'] ?? null,
                'numero'                => $numero . rand(10,1000000000),
                'type'                  => 'vente',
                'statut'                => 'validee',
                'sous_total'            => $sousTotal,
                'remise_globale_type'   => $data['remise_globale_type'] ?? null,
                'remise_globale_valeur' => $data['remise_globale_valeur'] ?? null,
                'total'                 => $total,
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
            $numero = $this->genererNumero($venteOrigine->entreprise_id, 'AV');

            $lignesAPersister = [];
            $sousTotal = 0;

            foreach ($lignesRetour as $ligne) {
                $totalLigne = $ligne['quantite'] * $ligne['prix_unitaire'];
                $sousTotal += $totalLigne;
                $lignesAPersister[] = array_merge($ligne, ['total_ligne' => $totalLigne]);
            }

            $avoir = Vente::create([
                'entreprise_id'     => $venteOrigine->entreprise_id,
                'entrepot_id'       => $venteOrigine->entrepot_id,
                'client_id'         => $venteOrigine->client_id,
                'numero'            => $numero,
                'type'              => 'avoir',
                'vente_origine_id'  => $venteOrigine->id,
                'statut'            => 'validee',
                'sous_total'        => $sousTotal,
                'total'             => $sousTotal,
                'statut_paiement'   => 'payee',
                'montant_paye'      => $sousTotal,
                'user_id'           => $userId,
                'created_at'        => now(),
            ]);

            foreach ($lignesAPersister as $ligne) {
                LigneVente::create([
                    'vente_id'                    => $avoir->id,
                    'produit_id'                  => $ligne['produit_id'],
                    'variante_id'                 => $ligne['variante_id'] ?? null,
                    'quantite'                    => $ligne['quantite'],
                    'prix_unitaire'               => $ligne['prix_unitaire'],
                    'total_ligne'                 => $ligne['total_ligne'],
                    'cout_moyen_pondere_snapshot' => 0,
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

    private function genererNumero(int $entrepriseId, ?string $suffix = null): string
    {
        $config = Configuration::where('entreprise_id', $entrepriseId)->first();
        $prefixe = ($config->prefixe_numero_vente ?? 'VTE') . ($suffix ? "-{$suffix}" : '');
        $annee = date('Y');

        $dernier = Vente::where('entreprise_id', $entrepriseId)
            ->where('numero', 'like', "{$prefixe}-{$annee}-%")
            ->lockForUpdate()
            ->orderByDesc('id')
            ->value('numero');

        $prochainSequentiel = $dernier ? ((int) substr($dernier, -6)) + 1 : 1;

        return sprintf('%s-%s-%06d', $prefixe, $annee, $prochainSequentiel);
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

    private function verifierCreditClient(array $data): void
    {
        if (empty($data['client_id'])) {
            return;
        }

        $client = Client::where('entreprise_id', $data['entreprise_id'])
            ->find($data['client_id']);

        if (!$client || $client->limite_credit === null) {
            return;
        }

        $sousTotal = 0;
        foreach ($data['lignes'] as $ligne) {
            $sousTotal += $this->calculerTotalLigne($ligne);
        }
        $totalVente = $this->appliquerRemiseGlobale($sousTotal, $data);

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
