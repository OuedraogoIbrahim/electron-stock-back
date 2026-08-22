<?php

namespace App\Http\Controllers\Api\Entreprise\Reports;

use App\Http\Controllers\Controller;
use App\Models\Vente;
use App\Models\User;
use App\Models\LigneVente;
use App\Models\Client;
use App\Models\Produit;
use App\Models\CategorieProduit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportsController extends Controller
{
    /**
     * Rapport des ventes journalières (Z-cash)
     */
    public function ventesJournalieres(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $date = $request->get('date', now()->toDateString());
        
        // Si la date demandée est dans le futur, utiliser la date du jour
        if (strtotime($date) > strtotime(now()->toDateString())) {
            $date = now()->toDateString();
        }
        
        \Log::info('Rapport ventes journalières', [
            'entreprise_id' => $entrepriseId,
            'date' => $date,
            'date_demandee' => $request->get('date')
        ]);

        $query = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->whereDate('created_at', $date)
            ->with(['client:id,nom', 'entrepot:id,nom', 'user:id,nom,prenom']);

        if ($request->filled('entrepot_id')) {
            $query->where('entrepot_id', $request->integer('entrepot_id'));
        }

        $ventes = $query->get();

        // Calculs globaux
        $caTotal = $ventes->sum('total');
        $caPaye = $ventes->sum('montant_paye');
        $caImpaye = $caTotal - $caPaye;
        $nombreVentes = $ventes->count();
        
        \Log::info('Données ventes', [
            'nombre_ventes' => $nombreVentes,
            'ca_total' => $caTotal
        ]);

        // Par mode de paiement
        $paiementsParMode = \DB::table('paiements_vente')
            ->join('ventes', 'paiements_vente.vente_id', '=', 'ventes.id')
            ->where('ventes.entreprise_id', $entrepriseId)
            ->where('ventes.type', 'vente')
            ->whereDate('ventes.created_at', $date)
            ->selectRaw('mode_paiement, SUM(montant) as total')
            ->groupBy('mode_paiement')
            ->get();

        // Par vendeur
        $ventesParVendeur = $ventes->groupBy('user_id')->map(function ($groupe) {
            $vendeur = $groupe->first()->user;
            return [
                'vendeur_id' => $groupe->first()->user_id,
                'vendeur_nom' => $vendeur ? $vendeur->nom . ' ' . $vendeur->prenom : 'Inconnu',
                'ca_total' => $groupe->sum('total'),
                'nombre_ventes' => $groupe->count(),
            ];
        })->values();

        // Top 5 produits
        $topProduits = \DB::table('lignes_vente')
            ->join('ventes', 'lignes_vente.vente_id', '=', 'ventes.id')
            ->join('produits', 'lignes_vente.produit_id', '=', 'produits.id')
            ->where('ventes.entreprise_id', $entrepriseId)
            ->where('ventes.type', 'vente')
            ->whereDate('ventes.created_at', $date)
            ->selectRaw('produits.nom, SUM(lignes_vente.quantite) as quantite_vendue, SUM(lignes_vente.quantite * lignes_vente.prix_unitaire) as ca_genere')
            ->groupBy('produits.id', 'produits.nom')
            ->orderByDesc('quantite_vendue')
            ->limit(5)
            ->get();

        // Top 5 clients
        $topClients = $ventes->whereNotNull('client_id')
            ->groupBy('client_id')
            ->map(function ($groupe) {
                $client = $groupe->first()->client;
                return [
                    'client_id' => $groupe->first()->client_id,
                    'client_nom' => $client ? $client->nom : 'Inconnu',
                    'ca_total' => $groupe->sum('total'),
                    'nombre_ventes' => $groupe->count(),
                ];
            })->values()->sortByDesc('ca_total')->take(5);

        // Comparaison avec jour précédent
        $datePrecedente = now()->subDay()->toDateString();
        $caPrecedent = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->whereDate('created_at', $datePrecedente)
            ->sum('total');

        $croissance = $caPrecedent > 0 ? (($caTotal - $caPrecedent) / $caPrecedent) * 100 : 0;

        return response()->json([
            'date' => $date,
            'ca_total' => $caTotal,
            'ca_paye' => $caPaye,
            'ca_impaye' => $caImpaye,
            'nombre_ventes' => $nombreVentes,
            'panier_moyen' => $nombreVentes > 0 ? $caTotal / $nombreVentes : 0,
            'paiements_par_mode' => $paiementsParMode,
            'ventes_par_vendeur' => $ventesParVendeur,
            'top_produits' => $topProduits,
            'top_clients' => $topClients,
            'croissance_vs_jour_precedent' => $croissance,
            'ca_jour_precedent' => $caPrecedent,
        ]);
    }

    /**
     * Rapport des ventes périodiques (semaine/mois/année)
     */
    public function ventesPeriodiques(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $periode = $request->get('periode', 'mois'); // jour, semaine, mois, annee
        $entrepotId = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        $query = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente');

        if ($entrepotId) {
            $query->where('entrepot_id', $entrepotId);
        }

        // Définir la période
        if ($periode === 'jour') {
            $query->whereDate('created_at', now()->toDateString());
        } elseif ($periode === 'semaine') {
            $query->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($periode === 'mois') {
            $query->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year);
        } elseif ($periode === 'annee') {
            $query->whereYear('created_at', now()->year);
        }

        $ventes = $query->get();

        $caTotal = $ventes->sum('total');
        $caPaye = $ventes->sum('montant_paye');
        $nombreVentes = $ventes->count();
        $panierMoyen = $nombreVentes > 0 ? $caTotal / $nombreVentes : 0;

        // Évolution jour par jour
        $evolution = \DB::table('ventes')
            ->where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->selectRaw('DATE(created_at) as date, SUM(total) as ca_total, COUNT(*) as nombre_ventes')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        // Produits les plus vendus
        $topProduits = \DB::table('lignes_vente')
            ->join('ventes', 'lignes_vente.vente_id', '=', 'ventes.id')
            ->join('produits', 'lignes_vente.produit_id', '=', 'produits.id')
            ->where('ventes.entreprise_id', $entrepriseId)
            ->where('ventes.type', 'vente');

        if ($entrepotId) {
            $topProduits->where('ventes.entrepot_id', $entrepotId);
        }

        if ($periode === 'jour') {
            $topProduits->whereDate('ventes.created_at', now()->toDateString());
        } elseif ($periode === 'semaine') {
            $topProduits->whereBetween('ventes.created_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($periode === 'mois') {
            $topProduits->whereMonth('ventes.created_at', now()->month)
                ->whereYear('ventes.created_at', now()->year);
        } elseif ($periode === 'annee') {
            $topProduits->whereYear('ventes.created_at', now()->year);
        }

        $topProduits = $topProduits->selectRaw('produits.nom, SUM(lignes_vente.quantite) as quantite_vendue, SUM(lignes_vente.quantite * lignes_vente.prix_unitaire) as ca_genere')
            ->groupBy('produits.id', 'produits.nom')
            ->orderByDesc('quantite_vendue')
            ->limit(10)
            ->get();

        // Clients les plus actifs
        $topClients = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->whereNotNull('client_id');

        if ($entrepotId) {
            $topClients->where('entrepot_id', $entrepotId);
        }

        if ($periode === 'jour') {
            $topClients->whereDate('created_at', now()->toDateString());
        } elseif ($periode === 'semaine') {
            $topClients->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($periode === 'mois') {
            $topClients->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year);
        } elseif ($periode === 'annee') {
            $topClients->whereYear('created_at', now()->year);
        }

        $topClients = $topClients->selectRaw('COALESCE(clients.nom, \'Client inconnu\') as nom, COUNT(ventes.id) as nombre_ventes, SUM(ventes.total) as ca_total')
            ->leftJoin('clients', 'ventes.client_id', '=', 'clients.id')
            ->groupBy('clients.id', 'clients.nom')
            ->orderByDesc('ca_total')
            ->limit(10)
            ->get();

        // Mode de paiement favori
        $modePaiementFavori = \DB::table('paiements_vente')
            ->join('ventes', 'paiements_vente.vente_id', '=', 'ventes.id')
            ->where('ventes.entreprise_id', $entrepriseId)
            ->where('ventes.type', 'vente');

        if ($entrepotId) {
            $modePaiementFavori->where('ventes.entrepot_id', $entrepotId);
        }

        if ($periode === 'jour') {
            $modePaiementFavori->whereDate('ventes.created_at', now()->toDateString());
        } elseif ($periode === 'semaine') {
            $modePaiementFavori->whereBetween('ventes.created_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($periode === 'mois') {
            $modePaiementFavori->whereMonth('ventes.created_at', now()->month)
                ->whereYear('ventes.created_at', now()->year);
        } elseif ($periode === 'annee') {
            $modePaiementFavori->whereYear('ventes.created_at', now()->year);
        }

        $modePaiementFavori = $modePaiementFavori->selectRaw('mode_paiement, SUM(montant) as total, COUNT(*) as nombre')
            ->groupBy('mode_paiement')
            ->orderByDesc('total')
            ->get();

        // Comparaison avec période précédente
        $caPrecedent = 0;
        if ($periode === 'jour') {
            $caPrecedent = Vente::where('entreprise_id', $entrepriseId)
                ->where('type', 'vente')
                ->whereDate('created_at', now()->subDay()->toDateString())
                ->sum('total');
        } elseif ($periode === 'semaine') {
            $caPrecedent = Vente::where('entreprise_id', $entrepriseId)
                ->where('type', 'vente')
                ->whereBetween('created_at', [now()->subWeek()->startOfWeek(), now()->subWeek()->endOfWeek()])
                ->sum('total');
        } elseif ($periode === 'mois') {
            $caPrecedent = Vente::where('entreprise_id', $entrepriseId)
                ->where('type', 'vente')
                ->whereMonth('created_at', now()->subMonth()->month)
                ->whereYear('created_at', now()->subMonth()->year)
                ->sum('total');
        } elseif ($periode === 'annee') {
            $caPrecedent = Vente::where('entreprise_id', $entrepriseId)
                ->where('type', 'vente')
                ->whereYear('created_at', now()->subYear()->year)
                ->sum('total');
        }

        $croissance = $caPrecedent > 0 ? (($caTotal - $caPrecedent) / $caPrecedent) * 100 : 0;

        return response()->json([
            'periode' => $periode,
            'ca_total' => $caTotal,
            'ca_paye' => $caPaye,
            'ca_impaye' => $caTotal - $caPaye,
            'nombre_ventes' => $nombreVentes,
            'panier_moyen' => $panierMoyen,
            'evolution' => $evolution,
            'top_produits' => $topProduits,
            'top_clients' => $topClients,
            'mode_paiement_favori' => $modePaiementFavori,
            'croissance_vs_periode_precedente' => $croissance,
            'ca_periode_precedente' => $caPrecedent,
        ]);
    }

    /**
     * Rapport par vendeur
     */
    public function parVendeur(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $vendeurId = $request->get('vendeur_id');
        $periode = $request->get('periode', 'mois');
        $entrepotId = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        $query = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente');

        if ($vendeurId) {
            $query->where('user_id', $vendeurId);
        }

        if ($entrepotId) {
            $query->where('entrepot_id', $entrepotId);
        }

        if ($periode === 'jour') {
            $query->whereDate('created_at', now()->toDateString());
        } elseif ($periode === 'semaine') {
            $query->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($periode === 'mois') {
            $query->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year);
        } elseif ($periode === 'annee') {
            $query->whereYear('created_at', now()->year);
        }

        $ventes = $query->with(['client:id,nom', 'entrepot:id,nom'])->get();

        $caTotal = $ventes->sum('total');
        $nombreVentes = $ventes->count();
        $panierMoyen = $nombreVentes > 0 ? $caTotal / $nombreVentes : 0;

        // Produits les plus vendus par ce vendeur
        $topProduits = \DB::table('lignes_vente')
            ->join('ventes', 'lignes_vente.vente_id', '=', 'ventes.id')
            ->join('produits', 'lignes_vente.produit_id', '=', 'produits.id')
            ->where('ventes.entreprise_id', $entrepriseId)
            ->where('ventes.type', 'vente');

        if ($vendeurId) {
            $topProduits->where('ventes.user_id', $vendeurId);
        }

        if ($entrepotId) {
            $topProduits->where('ventes.entrepot_id', $entrepotId);
        }

        if ($periode === 'jour') {
            $topProduits->whereDate('ventes.created_at', now()->toDateString());
        } elseif ($periode === 'semaine') {
            $topProduits->whereBetween('ventes.created_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($periode === 'mois') {
            $topProduits->whereMonth('ventes.created_at', now()->month)
                ->whereYear('ventes.created_at', now()->year);
        } elseif ($periode === 'annee') {
            $topProduits->whereYear('ventes.created_at', now()->year);
        }

        $topProduits = $topProduits->selectRaw('produits.nom, SUM(lignes_vente.quantite) as quantite_vendue, SUM(lignes_vente.quantite * lignes_vente.prix_unitaire) as ca_genere')
            ->groupBy('produits.id', 'produits.nom')
            ->orderByDesc('quantite_vendue')
            ->limit(10)
            ->get();

        // Performance vs autres vendeurs
        $autresVendeurs = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente');

        if ($vendeurId) {
            $autresVendeurs->where('user_id', '!=', $vendeurId);
        }

        if ($entrepotId) {
            $autresVendeurs->where('entrepot_id', $entrepotId);
        }

        if ($periode === 'jour') {
            $autresVendeurs->whereDate('created_at', now()->toDateString());
        } elseif ($periode === 'semaine') {
            $autresVendeurs->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($periode === 'mois') {
            $autresVendeurs->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year);
        } elseif ($periode === 'annee') {
            $autresVendeurs->whereYear('created_at', now()->year);
        }

        $caAutresVendeurs = $autresVendeurs->sum('total');
        $moyenneAutresVendeurs = $autresVendeurs->count() > 0 ? $caAutresVendeurs / $autresVendeurs->count() : 0;

        return response()->json([
            'vendeur_id' => $vendeurId,
            'ca_total' => $caTotal,
            'nombre_ventes' => $nombreVentes,
            'panier_moyen' => $panierMoyen,
            'top_produits' => $topProduits,
            'ca_autres_vendeurs' => $caAutresVendeurs,
            'moyenne_autres_vendeurs' => $moyenneAutresVendeurs,
            'performance_vs_moyenne' => $moyenneAutresVendeurs > 0 ? (($caTotal - $moyenneAutresVendeurs) / $moyenneAutresVendeurs) * 100 : 0,
        ]);
    }

    /**
     * Rapport par produit
     */
    public function parProduit(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $produitId = $request->get('produit_id');
        $periode = $request->get('periode', 'mois');
        $entrepotId = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        $query = \DB::table('lignes_vente')
            ->join('ventes', 'lignes_vente.vente_id', '=', 'ventes.id')
            ->join('produits', 'lignes_vente.produit_id', '=', 'produits.id')
            ->where('ventes.entreprise_id', $entrepriseId)
            ->where('ventes.type', 'vente');

        if ($produitId) {
            $query->where('produits.id', $produitId);
        }

        if ($entrepotId) {
            $query->where('ventes.entrepot_id', $entrepotId);
        }

        if ($periode === 'jour') {
            $query->whereDate('ventes.created_at', now()->toDateString());
        } elseif ($periode === 'semaine') {
            $query->whereBetween('ventes.created_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($periode === 'mois') {
            $query->whereMonth('ventes.created_at', now()->month)
                ->whereYear('ventes.created_at', now()->year);
        } elseif ($periode === 'annee') {
            $query->whereYear('ventes.created_at', now()->year);
        }

        $produits = $query->selectRaw('
                produits.id,
                produits.nom,
                SUM(lignes_vente.quantite) as quantite_vendue,
                SUM(lignes_vente.quantite * lignes_vente.prix_unitaire) as ca_genere,
                COUNT(DISTINCT ventes.id) as nombre_ventes
            ')
            ->groupBy('produits.id', 'produits.nom')
            ->orderByDesc('ca_genere')
            ->get();

        if ($produitId) {
            $produit = $produits->first();
            if ($produit) {
                // Évolution dans le temps
                $evolution = \DB::table('lignes_vente')
                    ->join('ventes', 'lignes_vente.vente_id', '=', 'ventes.id')
                    ->where('ventes.entreprise_id', $entrepriseId)
                    ->where('lignes_vente.produit_id', $produitId)
                    ->where('ventes.type', 'vente');

                if ($entrepotId) {
                    $evolution->where('ventes.entrepot_id', $entrepotId);
                }

                if ($periode === 'mois') {
                    $evolution->whereMonth('ventes.created_at', now()->month)
                        ->whereYear('ventes.created_at', now()->year);
                } elseif ($periode === 'annee') {
                    $evolution->whereYear('ventes.created_at', now()->year);
                }

                $evolution = $evolution->selectRaw('DATE(ventes.created_at) as date, SUM(lignes_vente.quantite) as quantite_vendue, SUM(lignes_vente.quantite * lignes_vente.prix_unitaire) as ca_genere')
                    ->groupBy('date')
                    ->orderBy('date')
                    ->get();

                // Stock actuel
                $stockActuel = \DB::table('stocks')
                    ->where('produit_id', $produitId);

                if ($entrepotId) {
                    $stockActuel->where('entrepot_id', $entrepotId);
                }

                $stockActuel = $stockActuel->sum('quantite');

                return response()->json([
                    'produit' => $produit,
                    'evolution' => $evolution,
                    'stock_actuel' => $stockActuel,
                ]);
            }
        }

        return response()->json([
            'produits' => $produits,
        ]);
    }

    /**
     * Rapport par client
     */
    public function parClient(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $clientId = $request->get('client_id');
        $periode = $request->get('periode', 'mois');

        $query = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente');

        if ($clientId) {
            $query->where('client_id', $clientId);
        }

        if ($periode === 'jour') {
            $query->whereDate('created_at', now()->toDateString());
        } elseif ($periode === 'semaine') {
            $query->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($periode === 'mois') {
            $query->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year);
        } elseif ($periode === 'annee') {
            $query->whereYear('created_at', now()->year);
        }

        $ventes = $query->with(['client:id,nom,telephone,email'])->get();

        $caTotal = $ventes->sum('total');
        $nombreVentes = $ventes->count();
        $creances = $ventes->where('statut_paiement', '!=', 'paye')->sum('total');

        // Détails des ventes
        $details = $ventes->map(function ($vente) {
            return [
                'id' => $vente->id,
                'numero' => $vente->numero,
                'date' => $vente->created_at,
                'total' => $vente->total,
                'montant_paye' => $vente->montant_paye,
                'statut_paiement' => $vente->statut_paiement,
                'client_nom' => $vente->client ? $vente->client->nom : 'Client inconnu',
            ];
        });

        // Avoirs émis pour ce client
        $avoirs = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'avoir')
            ->where('client_id', $clientId);

        if ($periode === 'jour') {
            $avoirs->whereDate('created_at', now()->toDateString());
        } elseif ($periode === 'semaine') {
            $avoirs->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($periode === 'mois') {
            $avoirs->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year);
        } elseif ($periode === 'annee') {
            $avoirs->whereYear('created_at', now()->year);
        }

        $avoirsTotal = $avoirs->sum('total');

        return response()->json([
            'client_id' => $clientId,
            'ca_total' => $caTotal,
            'nombre_ventes' => $nombreVentes,
            'creances' => $creances,
            'avoirs' => $avoirsTotal,
            'details' => $details,
        ]);
    }

    /**
     * Rapport financier
     */
    public function financier(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $periode = $request->get('periode', 'mois');

        $query = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente');

        if ($periode === 'jour') {
            $query->whereDate('created_at', now()->toDateString());
        } elseif ($periode === 'semaine') {
            $query->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($periode === 'mois') {
            $query->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year);
        } elseif ($periode === 'annee') {
            $query->whereYear('created_at', now()->year);
        }

        $ventes = $query->get();

        $caTotal = $ventes->sum('total');
        $caPaye = $ventes->sum('montant_paye');
        $creances = $ventes->where('statut_paiement', '!=', 'paye')->sum('total');

        // Avoirs émis
        $avoirs = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'avoir');

        if ($periode === 'jour') {
            $avoirs->whereDate('created_at', now()->toDateString());
        } elseif ($periode === 'semaine') {
            $avoirs->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($periode === 'mois') {
            $avoirs->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year);
        } elseif ($periode === 'annee') {
            $avoirs->whereYear('created_at', now()->year);
        }

        $avoirsTotal = $avoirs->sum('total');

        // Taux de recouvrement
        $tauxRecouvrement = $caTotal > 0 ? ($caPaye / $caTotal) * 100 : 0;

        // Cash-flow prévisionnel simplifié
        $entreeMensuelle = $caPaye * 1.2; // Estimation
        $sortieMensuelle = 0; // À calculer avec les coûts

        return response()->json([
            'periode' => $periode,
            'ca_total' => $caTotal,
            'ca_paye' => $caPaye,
            'creances' => $creances,
            'avoirs' => $avoirsTotal,
            'taux_recouvrement' => $tauxRecouvrement,
            'cash_flow_previsionnel' => [
                'entree_estimee' => $entreeMensuelle,
                'sortie_estimee' => $sortieMensuelle,
                'net_estime' => $entreeMensuelle - $sortieMensuelle,
            ],
        ]);
    }
}
