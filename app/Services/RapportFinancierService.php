<?php

namespace App\Services;

use App\Models\Configuration;
use App\Models\Depense;
use App\Models\Facture;
use App\Models\MouvementStock;
use App\Models\ReceptionFournisseur;
use App\Models\RetourFournisseur;
use App\Models\SessionCaisse;
use App\Models\Stock;
use App\Models\Vente;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class RapportFinancierService
{
    public function __construct(
        private TresorerieService $tresorerieService,
        private TvaService $tvaService,
    ) {}
    /**
     * Résout une plage de dates [Carbon $debut, Carbon $fin, string $label]
     * depuis une période prédéfinie ou des bornes explicites.
     */
    public function resolveDates(?string $periode = 'mois', ?string $dateDebut = null, ?string $dateFin = null): array
    {
        if ($dateDebut && $dateFin) {
            $debut = Carbon::parse($dateDebut)->startOfDay();
            $fin   = Carbon::parse($dateFin)->endOfDay();

            return [$debut, $fin, "Du {$debut->format('d/m/Y')} au {$fin->format('d/m/Y')}"];
        }

        return match ($periode) {
            'jour'    => [now()->startOfDay(), now()->endOfDay(), "Aujourd'hui (" . now()->format('d/m/Y') . ')'],
            'semaine' => [now()->startOfWeek(), now()->endOfWeek(), 'Cette semaine'],
            'annee'   => [now()->startOfYear(), now()->endOfYear(), 'Année ' . now()->year],
            default   => [now()->startOfMonth(), now()->endOfMonth(), 'Mois en cours (' . now()->translatedFormat('F Y') . ')'],
        };
    }

    /**
     * Calcule le Compte de Résultat simplifié et les indicateurs de trésorerie
     * sur la période demandée.
     */
    public function compteResultat(int $entrepriseId, Carbon $debut, Carbon $fin, ?int $entrepotId = null): array
    {
        $config     = Configuration::where('entreprise_id', $entrepriseId)->first();
        $tvaActivee = (bool) ($config?->tva_activee ?? false);

        // 1. Ventes validées (brut HT comptable 701 + TTC encaissé)
        $ventesQuery = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereBetween('created_at', [$debut, $fin]);

        if ($entrepotId) {
            $ventesQuery->where('entrepot_id', $entrepotId);
        }

        $statsVentes = (clone $ventesQuery)->selectRaw('
            COUNT(*) as nb_ventes,
            COALESCE(SUM(CASE WHEN total_ht > 0 THEN total_ht ELSE total END), 0) as ca_brut_ht,
            COALESCE(SUM(total), 0) as ca_brut_ttc,
            COALESCE(SUM(tva_montant), 0) as tva_ventes,
            COALESCE(SUM(montant_paye), 0) as ca_encaisse,
            COALESCE(SUM(CASE WHEN statut_paiement IN (\'impayee\', \'partielle\') AND total > montant_paye THEN total - montant_paye ELSE 0 END), 0) as creances_periode
        ')->first();

        $caBrutTtc       = (float) ($statsVentes->ca_brut_ttc ?? 0);
        $caBrut          = $tvaActivee ? (float) ($statsVentes->ca_brut_ht ?? 0) : $caBrutTtc;
        $tvaVentes       = (float) ($statsVentes->tva_ventes ?? 0);
        $caEncaisse      = (float) ($statsVentes->ca_encaisse ?? 0);
        $creancesPeriode = (float) ($statsVentes->creances_periode ?? 0);
        $nbVentes        = (int) ($statsVentes->nb_ventes ?? 0);

        // 2. Avoirs validés
        $avoirsQuery = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'avoir')
            ->where('statut', 'validee')
            ->whereBetween('created_at', [$debut, $fin]);

        if ($entrepotId) {
            $avoirsQuery->where('entrepot_id', $entrepotId);
        }

        $avoirsTotal = $tvaActivee
            ? (float) $avoirsQuery->selectRaw('COALESCE(SUM(CASE WHEN total_ht > 0 THEN total_ht ELSE total END), 0) as val')->value('val')
            : (float) $avoirsQuery->sum('total');
        $caNet       = max(0.0, round($caBrut - $avoirsTotal, 2));

        // 3. Coût d'achat des marchandises vendues (via cout_moyen_pondere_snapshot)
        $coutVentesQuery = DB::table('lignes_vente as lv')
            ->join('ventes as v', 'v.id', '=', 'lv.vente_id')
            ->where('v.entreprise_id', $entrepriseId)
            ->where('v.statut', 'validee')
            ->whereBetween('v.created_at', [$debut, $fin]);

        if ($entrepotId) {
            $coutVentesQuery->where('v.entrepot_id', $entrepotId);
        }

        $coutStats = $coutVentesQuery->selectRaw('
            COALESCE(SUM(CASE WHEN v.type = \'vente\' THEN lv.quantite * lv.cout_moyen_pondere_snapshot ELSE 0 END), 0) as cout_ventes,
            COALESCE(SUM(CASE WHEN v.type = \'avoir\' THEN lv.quantite * lv.cout_moyen_pondere_snapshot ELSE 0 END), 0) as cout_avoirs
        ')->first();

        $coutAchatsVendus = max(0.0, round((float) ($coutStats->cout_ventes ?? 0) - (float) ($coutStats->cout_avoirs ?? 0), 2));
        $margeBrute       = round($caNet - $coutAchatsVendus, 2);
        $tauxMargePct     = $caNet > 0 ? round(($margeBrute / $caNet) * 100, 2) : 0.0;

        // 4. Charges d'exploitation (Dépenses validées ou payées, hors brouillons et annulées)
        $depensesBase = Depense::where('depenses.entreprise_id', $entrepriseId)
            ->whereIn('depenses.statut', ['validee', 'payee'])
            ->whereBetween('depenses.date_depense', [$debut->toDateString(), $fin->toDateString()]);

        $totalChargesTtc = (float) (clone $depensesBase)->sum('montant_ttc');
        $totalChargesHt  = (float) (clone $depensesBase)->sum('montant_ht');
        $chargesPayees   = (float) (clone $depensesBase)->where('mode_paiement', '!=', 'credit')->sum('montant_ttc');

        $chargesParCategorie = (clone $depensesBase)
            ->join('categories_depense as cd', 'cd.id', '=', 'depenses.categorie_depense_id')
            ->groupBy('cd.id', 'cd.nom', 'cd.code_syscohada')
            ->orderByDesc('total_ttc')
            ->select([
                'cd.id as categorie_id',
                'cd.nom',
                'cd.code_syscohada',
                DB::raw('COUNT(depenses.id) as nombre'),
                DB::raw('SUM(depenses.montant_ht) as total_ht'),
                DB::raw('SUM(depenses.montant_ttc) as total_ttc'),
            ])
            ->get()
            ->map(fn ($r) => [
                'categorie_id'   => (int) $r->categorie_id,
                'nom'            => $r->nom,
                'code_syscohada' => $r->code_syscohada ?? '658',
                'nombre'         => (int) $r->nombre,
                'total_ht'       => (float) $r->total_ht,
                'total_ttc'      => (float) $r->total_ttc,
            ])
            ->values()
            ->toArray();

        // 5. Écarts de caisse sur les sessions fermées dans la période
        $ecartsQuery = SessionCaisse::where('entreprise_id', $entrepriseId)
            ->where('statut', 'fermee')
            ->whereBetween('date_fermeture', [$debut, $fin]);

        if ($entrepotId) {
            $ecartsQuery->where('entrepot_id', $entrepotId);
        }

        $ecartsCaisse = (float) ($ecartsQuery->sum('ecart') ?? 0);

        // 6. Écarts des inventaires validés, valorisés au coût figé sur le mouvement.
        $inventaires = MouvementStock::where('mouvements_stock.entreprise_id', $entrepriseId)
            ->join('inventaires as i', function ($jointure) {
                $jointure->on('i.id', '=', 'mouvements_stock.source_id')
                    ->on('i.entreprise_id', '=', 'mouvements_stock.entreprise_id');
            })
            ->where('mouvements_stock.source_type', 'inventaire')
            ->where('mouvements_stock.type', 'ajustement')
            ->whereIn('mouvements_stock.sens', ['negatif', 'positif'])
            ->where('i.statut', 'valide')
            ->whereBetween(DB::raw('COALESCE(i.date_cloture, mouvements_stock.created_at)'), [$debut, $fin])
            ->when($entrepotId, fn ($query) => $query->where('mouvements_stock.entrepot_id', $entrepotId))
            ->selectRaw("
                COALESCE(SUM(CASE WHEN sens = 'negatif' THEN quantite * cout_moyen_pondere_apres END), 0) AS pertes,
                COALESCE(SUM(CASE WHEN sens = 'positif' THEN quantite * cout_moyen_pondere_apres END), 0) AS excedents,
                COUNT(CASE WHEN cout_moyen_pondere_apres IS NULL THEN 1 END) AS sans_cout
            ")->first();
        $pertesInventaire = round((float) $inventaires->pertes, 2);
        $excedentsInventaire = round((float) $inventaires->excedents, 2);

        // 7. Achats fournisseurs sur la période (information de trésorerie)
        $receptionsQuery = ReceptionFournisseur::where('entreprise_id', $entrepriseId)
            ->whereBetween('created_at', [$debut, $fin]);

        if ($entrepotId) {
            $receptionsQuery->where('entrepot_id', $entrepotId);
        }

        $statsReceptions = $receptionsQuery->selectRaw('
            COALESCE(SUM(montant_total), 0) as total_achats,
            COALESCE(SUM(montant_paye), 0) as achats_payes
        ')->first();

        $totalAvoirsFournisseurs = (float) RetourFournisseur::where('entreprise_id', $entrepriseId)
            ->whereDate('date_avoir', '>=', $debut->toDateString())->whereDate('date_avoir', '<=', $fin->toDateString())
            ->when($entrepotId, fn ($query) => $query->whereHas('reception', fn ($parent) => $parent->where('entrepot_id', $entrepotId)))
            ->sum('montant_ttc');
        $totalAchats  = round((float) ($statsReceptions->total_achats ?? 0) - $totalAvoirsFournisseurs, 2);
        $achatsPayes  = (float) ($statsReceptions->achats_payes ?? 0);

        // 8. Résultat net d'exploitation (hors TVA récupérable lorsque la TVA est activée)
        $chargesComptables  = $tvaActivee ? $totalChargesHt : $totalChargesTtc;
        $resultatNet        = round($margeBrute - $chargesComptables + $ecartsCaisse - $pertesInventaire + $excedentsInventaire, 2);
        $tauxRentabilitePct = $caNet > 0 ? round(($resultatNet / $caNet) * 100, 2) : 0.0;
        $baseRecouvrement   = $caBrutTtc > 0 ? $caBrutTtc : $caBrut;
        $tauxRecouvrement   = $baseRecouvrement > 0 ? round(($caEncaisse / $baseRecouvrement) * 100, 2) : 0.0;

        // 9. Cash-flow net constaté sur la période
        $entreesTresorerie = $caEncaisse;
        $sortiesTresorerie = round($achatsPayes + $chargesPayees, 2);

        return [
            'tva_activee'                     => $tvaActivee,
            'ca_brut'                         => $caBrut,
            'ca_brut_ttc'                     => $caBrutTtc,
            'tva_collectee_periode'           => $tvaVentes,
            'avoirs'                          => $avoirsTotal,
            'ca_net'                          => $caNet,
            'nb_ventes'                       => $nbVentes,
            'cout_achats_marchandises_vendues'=> $coutAchatsVendus,
            'marge_brute'                     => $margeBrute,
            'taux_marge_pct'                  => $tauxMargePct,
            'charges_total_ht'                => $totalChargesHt,
            'charges_total_ttc'               => $totalChargesTtc,
            'charges_par_categorie'           => $chargesParCategorie,
            'ecarts_caisse'                   => $ecartsCaisse,
            'pertes_inventaire'               => $pertesInventaire,
            'excedents_inventaire'            => $excedentsInventaire,
            'nb_ecarts_inventaire_sans_cout'  => (int) $inventaires->sans_cout,
            'resultat_net_exploitation'       => $resultatNet,
            'taux_rentabilite_pct'            => $tauxRentabilitePct,
            'ca_paye'                         => $caEncaisse,
            'creances_periode'                => $creancesPeriode,
            'taux_recouvrement'               => $tauxRecouvrement,
            'achats_fournisseurs_total'       => $totalAchats,
            'achats_fournisseurs_payes'       => $achatsPayes,
            'cash_flow'                       => [
                'entrees_constatees' => $entreesTresorerie,
                'sorties_constatees' => $sortiesTresorerie,
                'net_constate'       => round($entreesTresorerie - $sortiesTresorerie, 2),
            ],
        ];
    }

    /**
     * Situation patrimoniale instantanée (Actif circulant & Passif court terme disponibles).
     */
    public function situationPatrimoniale(int $entrepriseId, ?int $entrepotId = null): array
    {
        // Stock valorisé au CMP
        $stockQuery = DB::table('stocks as s')
            ->join('entrepots as e', 'e.id', '=', 's.entrepot_id')
            ->where('e.entreprise_id', $entrepriseId);

        if ($entrepotId) {
            $stockQuery->where('s.entrepot_id', $entrepotId);
        }

        $valeurStockCmp = (float) $stockQuery->selectRaw('COALESCE(SUM(s.quantite * s.cout_moyen_pondere), 0) as val')->value('val');

        // Créances clients sur ventes
        $creancesVentes = (float) Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereIn('statut_paiement', ['impayee', 'partielle'])
            ->selectRaw('COALESCE(SUM(CASE WHEN total > montant_paye THEN total - montant_paye ELSE 0 END), 0) as creance')
            ->value('creance');

        // Créances factures autonomes (sans vente_id pour éviter le double comptage)
        $creancesFacturesAutonomes = (float) Facture::where('entreprise_id', $entrepriseId)
            ->whereNull('vente_id')
            ->where('statut', '!=', 'annulee')
            ->whereIn('statut_paiement', ['impayee', 'partielle'])
            ->selectRaw('COALESCE(SUM(CASE WHEN total_ttc > montant_paye THEN total_ttc - montant_paye ELSE 0 END), 0) as creance')
            ->value('creance');

        // Dettes fournisseurs (réceptions)
        $dettesFournisseurs = (float) ReceptionFournisseur::where('entreprise_id', $entrepriseId)
            ->whereIn('statut_paiement', ['impayee', 'partielle'])
            ->selectRaw('COALESCE(SUM('.ReceptionFournisseur::SOLDE_RESTANT_SQL.'), 0) as dette')
            ->value('dette');

        $avoirs = RetourFournisseur::where('entreprise_id', $entrepriseId)
            ->select('montant_ttc', 'montant_impute')->withSum('utilisations as montant_utilise', 'montant');
        $creditsFournisseurs = (float) DB::query()->fromSub($avoirs, 'avoirs')
            ->selectRaw('COALESCE(SUM(montant_ttc - montant_impute - COALESCE(montant_utilise, 0)), 0) AS credit')
            ->value('credit');

        // Dépenses à crédit non encore marquées payées
        $dettesDepenses = (float) Depense::where('entreprise_id', $entrepriseId)
            ->where('mode_paiement', 'credit')
            ->where('statut', 'validee')
            ->sum('montant_ttc');

        $soldesTresorerie = $this->tresorerieService->soldesParEntreprise($entrepriseId);
        $tvaMoisEnCours   = $this->tvaService->calculerPeriode($entrepriseId, now()->startOfMonth(), now()->endOfMonth());

        return [
            'valeur_stock_cmp'           => round($valeurStockCmp, 2),
            'creances_clients_total'     => round($creancesVentes + $creancesFacturesAutonomes, 2),
            'dettes_fournisseurs_total'  => round($dettesFournisseurs, 2),
            'credits_fournisseurs_disponibles' => round($creditsFournisseurs, 2),
            'dettes_charges_credit'      => round($dettesDepenses, 2),
            'tresorerie_totale'          => $soldesTresorerie['solde_global'],
            'comptes_tresorerie'         => $soldesTresorerie['comptes'],
            'tva_nette_estimee_mois'     => $tvaMoisEnCours['tva_nette_a_payer'],
        ];
    }
}
