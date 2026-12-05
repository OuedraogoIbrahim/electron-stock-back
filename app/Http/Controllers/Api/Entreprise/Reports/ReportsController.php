<?php

namespace App\Http\Controllers\Api\Entreprise\Reports;

use App\Http\Controllers\Controller;
use App\Models\Entreprise;
use App\Models\Vente;
use App\Services\RapportFinancierService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ReportsController extends Controller
{
    public function __construct(
        private RapportFinancierService $rapportFinancier,
    ) {}

    /**
     * Rapport des ventes journalières (Z-cash).
     */
    public function ventesJournalieres(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $date         = $request->get('date', now()->toDateString());
        if (strtotime($date) > strtotime(now()->toDateString())) {
            $date = now()->toDateString();
        }
        $entrepotId = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        $query = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereDate('created_at', $date)
            ->with(['client:id,nom', 'entrepot:id,nom', 'user:id,nom,prenom']);

        if ($entrepotId) {
            $query->where('entrepot_id', $entrepotId);
        }

        $ventes       = $query->get();
        $caTotal      = (float) $ventes->sum('total');
        $caPaye       = (float) $ventes->sum('montant_paye');
        $caImpaye     = max(0.0, $caTotal - $caPaye);
        $nombreVentes = $ventes->count();

        $paiementsParMode = DB::table('paiements_vente')
            ->join('ventes', 'paiements_vente.vente_id', '=', 'ventes.id')
            ->where('ventes.entreprise_id', $entrepriseId)
            ->where('ventes.type', 'vente')
            ->where('ventes.statut', 'validee')
            ->whereDate('ventes.created_at', $date)
            ->when($entrepotId, fn ($q) => $q->where('ventes.entrepot_id', $entrepotId))
            ->selectRaw('mode_paiement, SUM(montant) as total')
            ->groupBy('mode_paiement')
            ->get();

        $ventesParVendeur = $ventes->groupBy('user_id')->map(function ($groupe) {
            $vendeur = $groupe->first()->user;

            return [
                'vendeur_id'    => $groupe->first()->user_id,
                'vendeur_nom'   => $vendeur ? trim($vendeur->nom . ' ' . $vendeur->prenom) : 'Inconnu',
                'ca_total'      => (float) $groupe->sum('total'),
                'nombre_ventes' => $groupe->count(),
            ];
        })->values();

        $topProduits = DB::table('lignes_vente')
            ->join('ventes', 'lignes_vente.vente_id', '=', 'ventes.id')
            ->join('produits', 'lignes_vente.produit_id', '=', 'produits.id')
            ->where('ventes.entreprise_id', $entrepriseId)
            ->where('ventes.type', 'vente')
            ->where('ventes.statut', 'validee')
            ->whereDate('ventes.created_at', $date)
            ->when($entrepotId, fn ($q) => $q->where('ventes.entrepot_id', $entrepotId))
            ->selectRaw('produits.nom, SUM(lignes_vente.quantite) as quantite_vendue, SUM(lignes_vente.total_ligne) as ca_genere')
            ->groupBy('produits.id', 'produits.nom')
            ->orderByDesc('quantite_vendue')
            ->limit(5)
            ->get();

        $topClients = $ventes->whereNotNull('client_id')
            ->groupBy('client_id')
            ->map(function ($groupe) {
                $client = $groupe->first()->client;

                return [
                    'client_id'     => $groupe->first()->client_id,
                    'client_nom'    => $client ? $client->nom : 'Inconnu',
                    'ca_total'      => (float) $groupe->sum('total'),
                    'nombre_ventes' => $groupe->count(),
                ];
            })->values()->sortByDesc('ca_total')->take(5)->values();

        $datePrecedente = Carbon::parse($date)->subDay()->toDateString();
        $caPrecedent    = (float) Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereDate('created_at', $datePrecedente)
            ->when($entrepotId, fn ($q) => $q->where('entrepot_id', $entrepotId))
            ->sum('total');

        $croissance = $caPrecedent > 0 ? (($caTotal - $caPrecedent) / $caPrecedent) * 100 : 0;

        return response()->json([
            'date'                         => $date,
            'ca_total'                     => $caTotal,
            'ca_paye'                      => $caPaye,
            'ca_impaye'                    => $caImpaye,
            'nombre_ventes'                => $nombreVentes,
            'panier_moyen'                 => $nombreVentes > 0 ? $caTotal / $nombreVentes : 0,
            'paiements_par_mode'           => $paiementsParMode,
            'ventes_par_vendeur'           => $ventesParVendeur,
            'top_produits'                 => $topProduits,
            'top_clients'                  => $topClients,
            'croissance_vs_jour_precedent' => $croissance,
            'ca_jour_precedent'            => $caPrecedent,
        ]);
    }

    /**
     * Rapport des ventes périodiques (jour/semaine/mois/année ou personnalisé).
     */
    public function ventesPeriodiques(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $periode      = $request->get('periode', 'mois');
        $entrepotId   = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;
        [$debut, $fin] = $this->rapportFinancier->resolveDates(
            $periode,
            $request->get('date_debut'),
            $request->get('date_fin')
        );

        $ventes = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereBetween('created_at', [$debut, $fin])
            ->when($entrepotId, fn ($q) => $q->where('entrepot_id', $entrepotId))
            ->get();

        $caTotal      = (float) $ventes->sum('total');
        $caPaye       = (float) $ventes->sum('montant_paye');
        $nombreVentes = $ventes->count();
        $panierMoyen  = $nombreVentes > 0 ? $caTotal / $nombreVentes : 0;

        $evolution = DB::table('ventes')
            ->where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereBetween('created_at', [$debut, $fin])
            ->when($entrepotId, fn ($q) => $q->where('entrepot_id', $entrepotId))
            ->selectRaw('DATE(created_at) as date, SUM(total) as ca_total, COUNT(*) as nombre_ventes')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $topProduits = DB::table('lignes_vente')
            ->join('ventes', 'lignes_vente.vente_id', '=', 'ventes.id')
            ->join('produits', 'lignes_vente.produit_id', '=', 'produits.id')
            ->where('ventes.entreprise_id', $entrepriseId)
            ->where('ventes.type', 'vente')
            ->where('ventes.statut', 'validee')
            ->whereBetween('ventes.created_at', [$debut, $fin])
            ->when($entrepotId, fn ($q) => $q->where('ventes.entrepot_id', $entrepotId))
            ->selectRaw('produits.nom, SUM(lignes_vente.quantite) as quantite_vendue, SUM(lignes_vente.total_ligne) as ca_genere')
            ->groupBy('produits.id', 'produits.nom')
            ->orderByDesc('quantite_vendue')
            ->limit(10)
            ->get();

        $topClients = Vente::where('ventes.entreprise_id', $entrepriseId)
            ->where('ventes.type', 'vente')
            ->where('ventes.statut', 'validee')
            ->whereNotNull('ventes.client_id')
            ->whereBetween('ventes.created_at', [$debut, $fin])
            ->when($entrepotId, fn ($q) => $q->where('ventes.entrepot_id', $entrepotId))
            ->selectRaw('COALESCE(clients.nom, \'Client inconnu\') as nom, COUNT(ventes.id) as nombre_ventes, SUM(ventes.total) as ca_total')
            ->leftJoin('clients', 'ventes.client_id', '=', 'clients.id')
            ->groupBy('clients.id', 'clients.nom')
            ->orderByDesc('ca_total')
            ->limit(10)
            ->get();

        $modePaiementFavori = DB::table('paiements_vente')
            ->join('ventes', 'paiements_vente.vente_id', '=', 'ventes.id')
            ->where('ventes.entreprise_id', $entrepriseId)
            ->where('ventes.type', 'vente')
            ->where('ventes.statut', 'validee')
            ->whereBetween('ventes.created_at', [$debut, $fin])
            ->when($entrepotId, fn ($q) => $q->where('ventes.entrepot_id', $entrepotId))
            ->selectRaw('mode_paiement, SUM(montant) as total, COUNT(*) as nombre')
            ->groupBy('mode_paiement')
            ->orderByDesc('total')
            ->get();

        $dureeJours  = max(1, (int) $debut->diffInDays($fin) + 1);
        $debutPrec   = $debut->copy()->subDays($dureeJours);
        $finPrec     = $debut->copy()->subSecond();
        $caPrecedent = (float) Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereBetween('created_at', [$debutPrec, $finPrec])
            ->when($entrepotId, fn ($q) => $q->where('entrepot_id', $entrepotId))
            ->sum('total');

        $croissance = $caPrecedent > 0 ? (($caTotal - $caPrecedent) / $caPrecedent) * 100 : 0;

        return response()->json([
            'periode'                         => $periode,
            'ca_total'                        => $caTotal,
            'ca_paye'                         => $caPaye,
            'ca_impaye'                       => max(0.0, $caTotal - $caPaye),
            'nombre_ventes'                   => $nombreVentes,
            'panier_moyen'                    => $panierMoyen,
            'evolution'                       => $evolution,
            'top_produits'                    => $topProduits,
            'top_clients'                     => $topClients,
            'mode_paiement_favori'            => $modePaiementFavori,
            'croissance_vs_periode_precedente'=> $croissance,
            'ca_periode_precedente'           => $caPrecedent,
        ]);
    }

    /**
     * Rapport par vendeur.
     */
    public function parVendeur(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $vendeurId    = $request->filled('vendeur_id') ? $request->integer('vendeur_id') : null;
        $periode      = $request->get('periode', 'mois');
        $entrepotId   = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;
        [$debut, $fin] = $this->rapportFinancier->resolveDates($periode);

        $ventes = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereBetween('created_at', [$debut, $fin])
            ->when($vendeurId, fn ($q) => $q->where('user_id', $vendeurId))
            ->when($entrepotId, fn ($q) => $q->where('entrepot_id', $entrepotId))
            ->get();

        $caTotal      = (float) $ventes->sum('total');
        $nombreVentes = $ventes->count();
        $panierMoyen  = $nombreVentes > 0 ? $caTotal / $nombreVentes : 0;

        $topProduits = DB::table('lignes_vente')
            ->join('ventes', 'lignes_vente.vente_id', '=', 'ventes.id')
            ->join('produits', 'lignes_vente.produit_id', '=', 'produits.id')
            ->where('ventes.entreprise_id', $entrepriseId)
            ->where('ventes.type', 'vente')
            ->where('ventes.statut', 'validee')
            ->whereBetween('ventes.created_at', [$debut, $fin])
            ->when($vendeurId, fn ($q) => $q->where('ventes.user_id', $vendeurId))
            ->when($entrepotId, fn ($q) => $q->where('ventes.entrepot_id', $entrepotId))
            ->selectRaw('produits.nom, SUM(lignes_vente.quantite) as quantite_vendue, SUM(lignes_vente.total_ligne) as ca_genere')
            ->groupBy('produits.id', 'produits.nom')
            ->orderByDesc('quantite_vendue')
            ->limit(10)
            ->get();

        $autresVendeurs = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereBetween('created_at', [$debut, $fin])
            ->when($vendeurId, fn ($q) => $q->where('user_id', '!=', $vendeurId))
            ->when($entrepotId, fn ($q) => $q->where('entrepot_id', $entrepotId));

        $caAutresVendeurs      = (float) (clone $autresVendeurs)->sum('total');
        $nbAutresVendeurs      = (clone $autresVendeurs)->distinct('user_id')->count('user_id');
        $moyenneAutresVendeurs = $nbAutresVendeurs > 0 ? $caAutresVendeurs / $nbAutresVendeurs : 0;

        return response()->json([
            'vendeur_id'              => $vendeurId,
            'ca_total'                => $caTotal,
            'nombre_ventes'           => $nombreVentes,
            'panier_moyen'            => $panierMoyen,
            'top_produits'            => $topProduits,
            'ca_autres_vendeurs'      => $caAutresVendeurs,
            'moyenne_autres_vendeurs' => $moyenneAutresVendeurs,
            'performance_vs_moyenne'  => $moyenneAutresVendeurs > 0 ? (($caTotal - $moyenneAutresVendeurs) / $moyenneAutresVendeurs) * 100 : 0,
        ]);
    }

    /**
     * Rapport par produit.
     */
    public function parProduit(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $produitId    = $request->filled('produit_id') ? $request->integer('produit_id') : null;
        $periode      = $request->get('periode', 'mois');
        $entrepotId   = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;
        [$debut, $fin] = $this->rapportFinancier->resolveDates($periode);

        $query = DB::table('lignes_vente')
            ->join('ventes', 'lignes_vente.vente_id', '=', 'ventes.id')
            ->join('produits', 'lignes_vente.produit_id', '=', 'produits.id')
            ->where('ventes.entreprise_id', $entrepriseId)
            ->where('ventes.type', 'vente')
            ->where('ventes.statut', 'validee')
            ->whereBetween('ventes.created_at', [$debut, $fin])
            ->when($produitId, fn ($q) => $q->where('produits.id', $produitId))
            ->when($entrepotId, fn ($q) => $q->where('ventes.entrepot_id', $entrepotId))
            ->selectRaw('
                produits.id,
                produits.nom,
                SUM(lignes_vente.quantite) as quantite_vendue,
                SUM(lignes_vente.total_ligne) as ca_genere,
                SUM(lignes_vente.quantite * lignes_vente.cout_moyen_pondere_snapshot) as cout_total,
                COUNT(DISTINCT ventes.id) as nombre_ventes
            ')
            ->groupBy('produits.id', 'produits.nom')
            ->orderByDesc('ca_genere')
            ->orderBy('produits.id');

        if (! $produitId && $request->filled('page')) {
            $page = $query->paginate(20);

            return response()->json(['produits' => $page->items(), 'meta' => $this->metaPagination($page)]);
        }

        $produits = $query->get();

        if ($produitId && ($produit = $produits->first())) {
            $evolution = DB::table('lignes_vente')
                ->join('ventes', 'lignes_vente.vente_id', '=', 'ventes.id')
                ->where('ventes.entreprise_id', $entrepriseId)
                ->where('lignes_vente.produit_id', $produitId)
                ->where('ventes.type', 'vente')
                ->where('ventes.statut', 'validee')
                ->whereBetween('ventes.created_at', [$debut, $fin])
                ->when($entrepotId, fn ($q) => $q->where('ventes.entrepot_id', $entrepotId))
                ->selectRaw('DATE(ventes.created_at) as date, SUM(lignes_vente.quantite) as quantite_vendue, SUM(lignes_vente.total_ligne) as ca_genere')
                ->groupBy('date')
                ->orderBy('date')
                ->get();

            $stockActuel = DB::table('stocks')
                ->join('entrepots', 'stocks.entrepot_id', '=', 'entrepots.id')
                ->where('entrepots.entreprise_id', $entrepriseId)
                ->where('stocks.produit_id', $produitId)
                ->when($entrepotId, fn ($q) => $q->where('stocks.entrepot_id', $entrepotId))
                ->sum('stocks.quantite');

            return response()->json([
                'produit'      => $produit,
                'evolution'    => $evolution,
                'stock_actuel' => (int) $stockActuel,
            ]);
        }

        return response()->json(['produits' => $produits]);
    }

    /**
     * Rapport par client.
     */
    public function parClient(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $clientId     = $request->filled('client_id') ? $request->integer('client_id') : null;
        $periode      = $request->get('periode', 'mois');
        [$debut, $fin] = $this->rapportFinancier->resolveDates($periode);

        $query = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereBetween('created_at', [$debut, $fin])
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId));

        $totaux = (clone $query)->selectRaw('COUNT(*) AS nombre, SUM(total) AS ca, SUM(CASE
            WHEN statut_paiement IN (?, ?) AND total > COALESCE(montant_paye, 0)
            THEN total - COALESCE(montant_paye, 0) ELSE 0 END) AS creances', ['impayee', 'partielle'])->first();

        $query->with(['client:id,nom,telephone,email'])->latest()->orderByDesc('id');
        $page = $request->filled('page') ? $query->paginate(20) : null;
        $ventes = $page?->getCollection() ?? $query->get();

        $details = $ventes->map(fn ($vente) => [
            'id'              => $vente->id,
            'numero'          => $vente->numero,
            'date'            => $vente->created_at,
            'total'           => (float) $vente->total,
            'montant_paye'    => (float) $vente->montant_paye,
            'statut_paiement' => $vente->statut_paiement,
            'client_nom'      => $vente->client ? $vente->client->nom : 'Client comptant',
        ]);

        $avoirsTotal = (float) Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'avoir')
            ->where('statut', 'validee')
            ->whereBetween('created_at', [$debut, $fin])
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
            ->sum('total');

        return response()->json([
            'client_id'     => $clientId,
            'ca_total'      => (float) $totaux->ca,
            'nombre_ventes' => (int) $totaux->nombre,
            'creances'      => (float) $totaux->creances,
            'avoirs'        => $avoirsTotal,
            'details'       => $details,
            ...($page ? ['meta' => $this->metaPagination($page)] : []),
        ]);
    }

    private function metaPagination(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
        ];
    }

    /**
     * Rapport financier complet : Compte de résultat simplifié + Situation patrimoniale.
     */
    public function financier(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $periode      = $request->get('periode', 'mois');
        $entrepotId   = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        [$debut, $fin, $label] = $this->rapportFinancier->resolveDates(
            $periode,
            $request->get('date_debut'),
            $request->get('date_fin')
        );

        $resultat  = $this->rapportFinancier->compteResultat($entrepriseId, $debut, $fin, $entrepotId);
        $situation = $this->rapportFinancier->situationPatrimoniale($entrepriseId, $entrepotId);

        return response()->json([
            'periode'                => $periode,
            'periode_label'          => $label,
            'date_debut'             => $debut->toDateString(),
            'date_fin'               => $fin->toDateString(),
            'compte_resultat'        => $resultat,
            'situation_patrimoniale' => $situation,
            // Clés rétrocompatibles
            'ca_total'               => $resultat['ca_brut'],
            'ca_paye'                => $resultat['ca_paye'],
            'creances'               => $resultat['creances_periode'],
            'avoirs'                 => $resultat['avoirs'],
            'taux_recouvrement'      => $resultat['taux_recouvrement'],
            'cash_flow_previsionnel' => [
                'entree_estimee' => $resultat['cash_flow']['entrees_constatees'],
                'sortie_estimee' => $resultat['cash_flow']['sorties_constatees'],
                'net_estime'     => $resultat['cash_flow']['net_constate'],
            ],
        ]);
    }

    /**
     * Export PDF du Compte de Résultat et de la Situation Patrimoniale (DomPDF).
     */
    public function exportFinancierPdf(Request $request)
    {
        $entrepriseId = $request->user()->entreprise_id;
        $periode      = $request->get('periode', 'mois');
        $entrepotId   = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        [$debut, $fin, $label] = $this->rapportFinancier->resolveDates(
            $periode,
            $request->get('date_debut'),
            $request->get('date_fin')
        );

        $entreprise = Entreprise::with('configuration')->findOrFail($entrepriseId);
        $devise     = $entreprise->configuration->devise_defaut ?? 'XOF';
        $resultat   = $this->rapportFinancier->compteResultat($entrepriseId, $debut, $fin, $entrepotId);
        $situation  = $this->rapportFinancier->situationPatrimoniale($entrepriseId, $entrepotId);

        $pdf = Pdf::loadView('reports.financier-pdf', [
            'entreprise' => $entreprise,
            'devise'     => $devise,
            'label'      => $label,
            'dateDebut'  => $debut->format('d/m/Y'),
            'dateFin'    => $fin->format('d/m/Y'),
            'resultat'   => $resultat,
            'situation'  => $situation,
            'genereLe'   => now()->format('d/m/Y H:i'),
        ]);

        return $pdf->download("Compte_Resultat_{$debut->format('Ymd')}_{$fin->format('Ymd')}.pdf");
    }

    /**
     * Export Excel (.xlsx) du Compte de Résultat et du détail des charges.
     */
    public function exportFinancierExcel(Request $request)
    {
        $entrepriseId = $request->user()->entreprise_id;
        $periode      = $request->get('periode', 'mois');
        $entrepotId   = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        [$debut, $fin, $label] = $this->rapportFinancier->resolveDates(
            $periode,
            $request->get('date_debut'),
            $request->get('date_fin')
        );

        $entreprise = Entreprise::with('configuration')->findOrFail($entrepriseId);
        $devise     = $entreprise->configuration->devise_defaut ?? 'XOF';
        $resultat   = $this->rapportFinancier->compteResultat($entrepriseId, $debut, $fin, $entrepotId);
        $situation  = $this->rapportFinancier->situationPatrimoniale($entrepriseId, $entrepotId);

        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Compte de Résultat');

        // En-tête entreprise
        $sheet->setCellValue('A1', $entreprise->nom . ' — État Financier Simplifié (SYSCOHADA)');
        $sheet->mergeCells('A1:C1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $infosLegales = array_filter([
            $entreprise->ifu ? "IFU: {$entreprise->ifu}" : null,
            $entreprise->rccm ? "RCCM: {$entreprise->rccm}" : null,
            $entreprise->regime_fiscal ? "Régime: {$entreprise->regime_fiscal}" : null,
        ]);
        $sheet->setCellValue('A2', ($infosLegales ? implode(' | ', $infosLegales) . ' — ' : '') . "Période : {$label}");
        $sheet->mergeCells('A2:C2');

        // Colonnes
        $sheet->setCellValue('A4', 'Poste / Rubrique');
        $sheet->setCellValue('B4', 'Code SYSCOHADA');
        $sheet->setCellValue('C4', "Montant ({$devise})");
        $sheet->getStyle('A4:C4')->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle('A4:C4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1E293B');

        $rows = [
            ['Ventes de marchandises (CA Brut)', '701', $resultat['ca_brut']],
            ['Avoirs et retours clients (-)', '709', -$resultat['avoirs']],
            ['Chiffre d\'affaires net', '', $resultat['ca_net']],
            ['Coût d\'achat des marchandises vendues (-)', '601 / 603', -$resultat['cout_achats_marchandises_vendues']],
            ['Marge commerciale (Marge Brute)', 'SIG', $resultat['marge_brute']],
        ];

        foreach ($resultat['charges_par_categorie'] as $cat) {
            $rows[] = ["Charge : {$cat['nom']} (-)", $cat['code_syscohada'], -($resultat['tva_activee'] ? $cat['total_ht'] : $cat['total_ttc'])];
        }

        $chargesComptables = $resultat['tva_activee'] ? $resultat['charges_total_ht'] : $resultat['charges_total_ttc'];
        $rows[] = ['Total charges d\'exploitation (-)', 'Classe 6', -$chargesComptables];
        $rows[] = ['Écarts de caisse constatés', '658 / 758', $resultat['ecarts_caisse']];
        $rows[] = ['Pertes d’inventaire', '', -$resultat['pertes_inventaire']];
        $rows[] = ['Excédents d’inventaire', '', $resultat['excedents_inventaire']];
        if ($resultat['nb_ecarts_inventaire_sans_cout'] > 0) {
            $rows[] = ["Ajustements d’inventaire sans coût enregistré ({$resultat['nb_ecarts_inventaire_sans_cout']})", '', ''];
        }
        $rows[] = ['RÉSULTAT NET D\'EXPLOITATION', '131 / 139', $resultat['resultat_net_exploitation']];
        $rows[] = ['', '', ''];
        $rows[] = ['--- SITUATION PATRIMONIALE INSTANTANÉE ---', '', ''];
        $rows[] = ['Stock valorisé au CMP (Actif)', '31', $situation['valeur_stock_cmp']];
        $rows[] = ['Créances clients restant dues (Actif)', '411', $situation['creances_clients_total']];
        $rows[] = ['Dettes fournisseurs restant dues (Passif)', '401', $situation['dettes_fournisseurs_total']];
        $rows[] = ['Crédits fournisseurs disponibles (Actif)', '401', $situation['credits_fournisseurs_disponibles']];
        $rows[] = ['Charges à crédit impayées (Passif)', '408', $situation['dettes_charges_credit']];

        $rowIdx = 5;
        foreach ($rows as $r) {
            $sheet->setCellValue("A{$rowIdx}", $r[0]);
            $sheet->setCellValue("B{$rowIdx}", $r[1]);
            if ($r[2] !== '') {
                $sheet->setCellValue("C{$rowIdx}", (float) $r[2]);
                $sheet->getStyle("C{$rowIdx}")->getNumberFormat()->setFormatCode('#,##0.00');
                $sheet->getStyle("C{$rowIdx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            }
            if (in_array($r[0], ['Chiffre d\'affaires net', 'Marge commerciale (Marge Brute)', 'RÉSULTAT NET D\'EXPLOITATION'], true)) {
                $sheet->getStyle("A{$rowIdx}:C{$rowIdx}")->getFont()->setBold(true);
            }
            $rowIdx++;
        }

        foreach (['A' => 45, 'B' => 18, 'C' => 22] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $filename = "Compte_Resultat_{$debut->format('Ymd')}_{$fin->format('Ymd')}.xlsx";

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
