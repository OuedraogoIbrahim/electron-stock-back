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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function stats(Request $request): JsonResponse
    {
        $entreprisesId = $request->user()->entreprise_id;
        $entrepotId = $request->filled('entrepot_id') ? $request->integer('entrepot_id') : null;

        // Chiffre d'affaires
        $ventesQuery = Vente::where('entreprise_id', $entreprisesId);
        if ($entrepotId) {
            $ventesQuery->where('entrepot_id', $entrepotId);
        }

        $caAujourdhui = (float) $ventesQuery->clone()->whereDate('created_at', today())->sum('total');
        $caSemaine = (float) $ventesQuery->clone()->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()])->sum('total');
        $caMois = (float) $ventesQuery->clone()->whereMonth('created_at', now()->month)->whereYear('created_at', now()->year)->sum('total');

        // Montants payés et impayés du mois
        $payeMois = (float) $ventesQuery->clone()->whereMonth('created_at', now()->month)->whereYear('created_at', now()->year)->sum('montant_paye');
        $impayeMois = $caMois - $payeMois;

        // Nombre de ventes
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
        if ($request->user()->entreprise->configuration->sessions_caisse_obligatoires) {
            // À implémenter avec la logique des sessions de caisse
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

        $query = Vente::where('entreprise_id', $entreprisesId);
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

        // Dernières ventes
        $ventesQuery = Vente::where('entreprise_id', $entreprisesId)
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
}
