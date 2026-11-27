<?php

namespace App\Http\Controllers\Api\Entreprise\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Vente;
use App\Models\ReceptionFournisseur;
use App\Models\Produit;
use App\Models\Entrepot;
use App\Models\User;
use App\Models\Client;
use App\Models\Fournisseur;
use App\Models\CategorieProduit;
use App\Models\PaiementVente;
use App\Models\SessionCaisse;
use App\Models\Stock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function stats(Request $request): JsonResponse
    {
        $entreprisesId = $request->user()->entreprise_id;
        $entrepotId = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        // Chiffre d'affaires - exclure les avoirs
        $ventesQuery = Vente::where('entreprise_id', $entreprisesId)
            ->where('type', 'vente');
        if ($entrepotId) {
            $ventesQuery->where('entrepot_id', $entrepotId);
        }

        $caAujourdhui = (float) $ventesQuery->clone()->whereDate('created_at', today())->sum('total');
        $caSemaine = (float) $ventesQuery->clone()->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()])->sum('total');
        $caMois = (float) $ventesQuery->clone()->whereMonth('created_at', now()->month)->whereYear('created_at', now()->year)->sum('total');

        // Montants payés et impayés du mois - exclure les avoirs
        $payeMois = (float) $ventesQuery->clone()->whereMonth('created_at', now()->month)->whereYear('created_at', now()->year)->sum('montant_paye');
        $impayeMois = $caMois - $payeMois;

        // Nombre de ventes - exclure les avoirs
        $nbVentesAujourdhui = $ventesQuery->clone()->whereDate('created_at', today())->count();
        $nbVentesSemaine = $ventesQuery->clone()->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()])->count();
        $nbVentesMois = $ventesQuery->clone()->whereMonth('created_at', now()->month)->whereYear('created_at', now()->year)->count();

        // Nombre d'utilisateurs
        $nbUsers = User::where('entreprise_id', $entreprisesId)->count();

        // Clients actifs (total)
        $clientsActifs = 0;
        if ($request->user()->entreprise->configuration->gestion_clients_activee) {
            $clientsActifs = Client::where('entreprise_id', $entreprisesId)->count();
        }

        // Fournisseurs actifs (total)
        $fournisseursActifs = Fournisseur::where('entreprise_id', $entreprisesId)->count();

        // Solde caisse (si sessions obligatoires)
        $soldeCaisse = null;
        if ($request->user()->entreprise->configuration?->sessions_caisse_obligatoires) {
            $sessionsQuery = SessionCaisse::where('entreprise_id', $entreprisesId)
                ->where('statut', 'ouverte');
            if ($entrepotId) {
                $sessionsQuery->where('entrepot_id', $entrepotId);
            }
            $sessionsOuvertes = $sessionsQuery->get();
            if ($sessionsOuvertes->isNotEmpty()) {
                $sessionIds = $sessionsOuvertes->pluck('id');
                $totalInitial = (float) $sessionsOuvertes->sum('montant_initial');
                $especesEncaissees = (float) PaiementVente::whereIn('vente_id', function ($q) use ($sessionIds) {
                    $q->select('id')->from('ventes')->whereIn('session_caisse_id', $sessionIds);
                })
                    ->where('mode_paiement', 'especes')
                    ->sum('montant');
                $soldeCaisse = $totalInitial + $especesEncaissees;
            } else {
                $soldeCaisse = 0.0;
            }
        }

        return response()->json([
            'ca' => [
                'aujourdhui' => $caAujourdhui,
                'semaine' => $caSemaine,
                'mois' => $caMois,
                'paye_mois' => $payeMois,
                'impaye_mois' => $impayeMois,
            ],
            'ventes' => [
                'aujourdhui' => $nbVentesAujourdhui,
                'semaine' => $nbVentesSemaine,
                'mois' => $nbVentesMois,
            ],
            'utilisateurs' => $nbUsers,
            'clients_actifs' => $clientsActifs,
            'fournisseurs_actifs' => $fournisseursActifs,
            'solde_caisse' => $soldeCaisse,
        ]);
    }

    public function evolutionVentes(Request $request): JsonResponse
    {
        $entreprisesId = $request->user()->entreprise_id;
        $entrepotId = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;
        $periode = $request->get('periode', '7jours'); // '7jours', '30jours' ou '90jours'

        $query = Vente::where('entreprise_id', $entreprisesId)
            ->where('type', 'vente');
        if ($entrepotId) {
            $query->where('entrepot_id', $entrepotId);
        }

        if ($periode === '7jours') {
            $query->whereBetween('created_at', [now()->subDays(6)->startOfDay(), now()->endOfDay()]);
        } elseif ($periode === '30jours') {
            $query->whereBetween('created_at', [now()->subDays(29)->startOfDay(), now()->endOfDay()]);
        } else {
            $query->whereBetween('created_at', [now()->subDays(89)->startOfDay(), now()->endOfDay()]);
        }

        $donnees = $query->selectRaw('
                DATE(created_at) as date,
                SUM(total) as ca_total,
                SUM(montant_paye) as ca_paye,
                SUM(total - montant_paye) as ca_impaye
            ')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        return response()->json([
            'periode' => $periode,
            'donnees' => $donnees,
        ]);
    }

    public function topProduits(Request $request): JsonResponse
    {
        $entreprisesId = $request->user()->entreprise_id;
        $entrepotId = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        $query = \DB::table('lignes_vente')
            ->join('ventes', 'lignes_vente.vente_id', '=', 'ventes.id')
            ->join('produits', 'lignes_vente.produit_id', '=', 'produits.id')
            ->where('ventes.entreprise_id', $entreprisesId)
            ->where('ventes.type', 'vente')
            ->whereMonth('ventes.created_at', now()->month)
            ->whereYear('ventes.created_at', now()->year);

        if ($entrepotId) {
            $query->where('ventes.entrepot_id', $entrepotId);
        }

        $topProduits = $query->selectRaw('
                produits.nom,
                SUM(lignes_vente.quantite) as quantite_vendue,
                SUM(lignes_vente.quantite * lignes_vente.prix_unitaire) as ca_genere
            ')
            ->groupBy('produits.id', 'produits.nom')
            ->orderByDesc('quantite_vendue')
            ->limit(5)
            ->get();

        return response()->json([
            'top_produits' => $topProduits,
        ]);
    }

    public function repartitionPaiements(Request $request): JsonResponse
    {
        $entreprisesId = $request->user()->entreprise_id;
        $entrepotId = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        $query = \DB::table('paiements_vente')
            ->join('ventes', 'paiements_vente.vente_id', '=', 'ventes.id')
            ->where('ventes.entreprise_id', $entreprisesId)
            ->whereMonth('ventes.created_at', now()->month)
            ->whereYear('ventes.created_at', now()->year);

        if ($entrepotId) {
            $query->where('ventes.entrepot_id', $entrepotId);
        }

        $repartition = $query->selectRaw('
                mode_paiement,
                SUM(montant) as total,
                COUNT(*) as nombre
            ')
            ->groupBy('mode_paiement')
            ->get();

        return response()->json([
            'repartition' => $repartition,
        ]);
    }

    public function activiteRecente(Request $request): JsonResponse
    {
        $entreprisesId = $request->user()->entreprise_id;
        $entrepotId = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        // Dernières ventes - exclure les avoirs
        $ventesQuery = Vente::where('entreprise_id', $entreprisesId)
            ->where('type', 'vente')
            ->with(['client:id,nom', 'entrepot:id,nom'])
            ->orderByDesc('created_at')
            ->limit(5);
        if ($entrepotId) {
            $ventesQuery->where('entrepot_id', $entrepotId);
        }
        $dernieresVentes = $ventesQuery->get();

        // Dernières réceptions
        $receptionsQuery = ReceptionFournisseur::where('entreprise_id', $entreprisesId)
            ->with(['fournisseur:id,nom', 'entrepot:id,nom'])
            ->orderByDesc('created_at')
            ->limit(5);
        if ($entrepotId) {
            $receptionsQuery->where('entrepot_id', $entrepotId);
        }
        $dernieresReceptions = $receptionsQuery->get();

        return response()->json([
            'dernieres_ventes' => $dernieresVentes,
            'dernieres_receptions' => $dernieresReceptions,
        ]);
    }

    public function topClients(Request $request): JsonResponse
    {
        $entreprisesId = $request->user()->entreprise_id;
        $entrepotId = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        $query = Vente::where('ventes.entreprise_id', $entreprisesId)
            ->where('type', 'vente')
            ->whereMonth('ventes.created_at', now()->month)
            ->whereYear('ventes.created_at', now()->year);

        if ($entrepotId) {
            $query->where('entrepot_id', $entrepotId);
        }

        $topClients = $query->selectRaw('
                COALESCE(clients.nom, \'Client inconnu\') as nom,
                COUNT(ventes.id) as nombre_ventes,
                SUM(ventes.total) as ca_total
            ')
            ->leftJoin('clients', 'ventes.client_id', '=', 'clients.id')
            ->groupBy('clients.id', 'clients.nom')
            ->orderByDesc('ca_total')
            ->limit(5)
            ->get();

        return response()->json([
            'top_clients' => $topClients,
        ]);
    }

    public function evolutionStock(Request $request): JsonResponse
    {
        $entreprisesId = $request->user()->entreprise_id;
        $entrepotId = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;
        $periode = $request->get('periode', '7jours');

        if ($periode === '7jours') {
            $startDate = now()->subDays(6)->startOfDay();
        } elseif ($periode === '30jours') {
            $startDate = now()->subDays(29)->startOfDay();
        } else {
            $startDate = now()->subDays(89)->startOfDay();
        }

        $endDate = now()->endOfDay();

        // Pour l'évolution du stock, on utilise les mouvements de stock
        $mouvements = \DB::table('mouvements_stock')
            ->where('mouvements_stock.entreprise_id', $entreprisesId)
            ->whereBetween('created_at', [$startDate, $endDate]);

        if ($entrepotId) {
            $mouvements->where('mouvements_stock.entrepot_id', $entrepotId);
        }

        $donnees = $mouvements->selectRaw('
                DATE(created_at) as date,
                SUM(CASE WHEN type = \'entree\' THEN quantite ELSE 0 END) as entrees,
                SUM(CASE WHEN type = \'sortie\' THEN quantite ELSE 0 END) as sorties,
                SUM(CASE WHEN type = \'entree\' THEN quantite ELSE -quantite END) as variation
            ')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        // Stock actuel - passer par les entrepôts de l'entreprise
        $entrepotIds = Entrepot::where('entreprise_id', $entreprisesId)->pluck('id');
        if ($entrepotId) {
            $entrepotIds = [$entrepotId];
        }

        $stockTotal = Stock::whereIn('entrepot_id', $entrepotIds)->sum('quantite');

        return response()->json([
            'periode' => $periode,
            'stock_actuel' => $stockTotal,
            'donnees' => $donnees,
        ]);
    }

    public function repartitionCategories(Request $request): JsonResponse
    {
        $entreprisesId = $request->user()->entreprise_id;
        $entrepotId = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        $query = \DB::table('lignes_vente')
            ->join('ventes', 'lignes_vente.vente_id', '=', 'ventes.id')
            ->join('produits', 'lignes_vente.produit_id', '=', 'produits.id')
            ->leftJoin('categories_produits', 'produits.categorie_id', '=', 'categories_produits.id')
            ->where('ventes.entreprise_id', $entreprisesId)
            ->where('ventes.type', 'vente')
            ->whereMonth('ventes.created_at', now()->month)
            ->whereYear('ventes.created_at', now()->year);

        if ($entrepotId) {
            $query->where('ventes.entrepot_id', $entrepotId);
        }

        $repartition = $query->selectRaw('
                COALESCE(categories_produits.nom, \'Sans catégorie\') as nom,
                SUM(lignes_vente.quantite * lignes_vente.prix_unitaire) as ca_total,
                COUNT(DISTINCT ventes.id) as nombre_ventes
            ')
            ->groupBy('categories_produits.id', 'categories_produits.nom')
            ->orderByDesc('ca_total')
            ->get();

        return response()->json([
            'repartition' => $repartition,
        ]);
    }
}
