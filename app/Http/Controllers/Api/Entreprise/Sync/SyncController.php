<?php

namespace App\Http\Controllers\Api\Entreprise\Sync;

use App\Http\Controllers\Controller;
use App\Models\Configuration;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Entrepot;
use App\Models\CategorieDepense;
use App\Models\CategorieProduit;
use App\Models\CompteTresorerie;
use App\Models\DeclarationTva;
use App\Models\Depense;
use App\Models\Immobilisation;
use App\Models\MouvementTresorerie;
use App\Models\Produit;
use App\Models\MouvementStock;
use App\Models\Stock;
use App\Models\VarianteProduit;
use App\Models\Client;
use App\Models\SessionCaisse;
use App\Models\Vente;
use App\Models\Fournisseur;
use App\Models\ReceptionFournisseur;
use App\Models\LigneReceptionFournisseur;
use App\Models\Facture;
use App\Models\Devis;
use App\Rules\ExisteDansEntreprise;
use App\Services\PlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SyncController extends Controller
{
    public function __construct(private readonly PlanService $plans)
    {
    }

    /**
     * GET /entreprise/sync-status
     * Renvoie le statut de synchronisation des données de l'entreprise.
     */
    public function status(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;

        // 1. Configuration
        $configQuery = Configuration::where('entreprise_id', $entrepriseId);
        $configUpdatedAt = $configQuery->max('updated_at');

        // 2. Roles (rôles système + rôles personnalisés de l'entreprise)
        $rolesQuery = Role::where(function ($query) use ($entrepriseId) {
            $query->where('est_systeme', true)
                  ->orWhere('entreprise_id', $entrepriseId);
        });
        $rolesUpdatedAt = $rolesQuery->max('updated_at');
        $rolesCount = $rolesQuery->count();

        // 3. Permissions (toutes les permissions globales)
        $permissionsUpdatedAt = Permission::max('updated_at');
        $permissionsCount = Permission::count();

        // 4. Users (de l'entreprise)
        $usersQuery = User::where('entreprise_id', $entrepriseId);
        $usersUpdatedAt = $usersQuery->max('updated_at');
        $usersCount = $usersQuery->count();

        // 5. Entrepôts
        $entrepotsQuery = Entrepot::where('entreprise_id', $entrepriseId);
        $entrepotsUpdatedAt = $entrepotsQuery->max('updated_at');
        $entrepotsCount = $entrepotsQuery->count();

        // 6. Catégories produits
        $categoriesQuery = CategorieProduit::where('entreprise_id', $entrepriseId);
        $categoriesUpdatedAt = $categoriesQuery->max('updated_at');
        $categoriesCount = $categoriesQuery->count();

        // 7. Produits
        $produitsQuery = Produit::where('entreprise_id', $entrepriseId);
        $produitsUpdatedAt = $produitsQuery->max('updated_at');
        $produitsCount = $produitsQuery->count();

        // 8. Stocks
        $stocksQuery = Stock::whereHas('produit', function ($q) use ($entrepriseId) {
            $q->where('entreprise_id', $entrepriseId);
        });
        $stocksUpdatedAt = $stocksQuery->max('updated_at');
        $stocksCount = $stocksQuery->count();

        // 9. Mouvements de stock (created_at uniquement — modèle immuable)
        $mouvementsQuery = MouvementStock::where('entreprise_id', $entrepriseId);
        $mouvementsUpdatedAt = $mouvementsQuery->max('created_at');
        $mouvementsCount = $mouvementsQuery->count();

        // 9. Variantes produits
        $variantesQuery = VarianteProduit::whereHas('produit', function ($q) use ($entrepriseId) {
            $q->where('entreprise_id', $entrepriseId);
        });
        $variantesUpdatedAt = $variantesQuery->max('updated_at');
        $variantesCount = $variantesQuery->count();

        // 10. Clients
        $clientsQuery = Client::where('entreprise_id', $entrepriseId);
        $clientsUpdatedAt = $clientsQuery->max('updated_at');
        $clientsCount = $clientsQuery->count();

        // 11. Sessions caisse
        $sessionsQuery = SessionCaisse::where('entreprise_id', $entrepriseId);
        $sessionsUpdatedAt = $sessionsQuery->max('updated_at');
        $sessionsCount = $sessionsQuery->count();

        // 12. Ventes (created_at — immuable)
        $ventesQuery = Vente::where('entreprise_id', $entrepriseId);
        $ventesUpdatedAt = $ventesQuery->max('created_at');
        $ventesCount = $ventesQuery->count();

        // 13. Fournisseurs
        $fournisseursQuery = Fournisseur::where('entreprise_id', $entrepriseId);
        $fournisseursUpdatedAt = $fournisseursQuery->max('updated_at');
        $fournisseursCount = $fournisseursQuery->count();

        // 14. Réceptions fournisseurs
        $receptionsQuery = ReceptionFournisseur::where('entreprise_id', $entrepriseId);
        $receptionsUpdatedAt = $receptionsQuery->max(DB::raw('COALESCE(updated_at, created_at)'));
        $receptionsCount = $receptionsQuery->count();

        // 15. Factures
        $facturesQuery = Facture::where('entreprise_id', $entrepriseId);
        $facturesUpdatedAt = $facturesQuery->max('updated_at');
        $facturesCount = $facturesQuery->count();

        // 16. Devis
        $devisQuery = Devis::where('entreprise_id', $entrepriseId);
        $devisUpdatedAt = $devisQuery->max('updated_at');
        $devisCount = $devisQuery->count();

        // 17. Catégories de dépenses
        $categoriesDepenseQuery = CategorieDepense::where('entreprise_id', $entrepriseId);
        $categoriesDepenseUpdatedAt = $categoriesDepenseQuery->max('updated_at');
        $categoriesDepenseCount = $categoriesDepenseQuery->count();

        // 18. Dépenses
        $depensesQuery = Depense::where('entreprise_id', $entrepriseId);
        $depensesUpdatedAt = $depensesQuery->max('updated_at');
        $depensesCount = $depensesQuery->count();

        // 19. Comptes de trésorerie
        $comptesTresorerieQuery = CompteTresorerie::where('entreprise_id', $entrepriseId);
        $comptesTresorerieUpdatedAt = $comptesTresorerieQuery->max('updated_at');
        $comptesTresorerieCount = $comptesTresorerieQuery->count();

        // 20. Mouvements de trésorerie
        $mouvementsTresorerieQuery = MouvementTresorerie::where('entreprise_id', $entrepriseId);
        $mouvementsTresorerieUpdatedAt = $mouvementsTresorerieQuery->max('updated_at');
        $mouvementsTresorerieCount = $mouvementsTresorerieQuery->count();

        // 21. Déclarations TVA
        $declarationsTvaQuery = DeclarationTva::where('entreprise_id', $entrepriseId);
        $declarationsTvaUpdatedAt = $declarationsTvaQuery->max('updated_at');
        $declarationsTvaCount = $declarationsTvaQuery->count();

        $fonctionnalites = $this->plans->fonctionnalites(
            $this->plans->planPourEntreprise((int) $entrepriseId)
        );

        $immobilisations = [];
        if (
            ($fonctionnalites['comptabilite'] ?? false)
            && $request->user()->can('immobilisation.view')
        ) {
            $biens = Immobilisation::where('entreprise_id', $entrepriseId);
            $derniereMiseAJour = $biens->max('updated_at');
            $immobilisations['immobilisations'] = [
                'updated_at' => $derniereMiseAJour ? \Carbon\Carbon::parse($derniereMiseAJour)->toIso8601String() : null,
                'count' => $biens->count(),
            ];
        }

        $data = [
                'configuration' => [
                    'updated_at' => $configUpdatedAt ? \Carbon\Carbon::parse($configUpdatedAt)->toIso8601String() : null,
                ],
                'roles' => [
                    'updated_at' => $rolesUpdatedAt ? \Carbon\Carbon::parse($rolesUpdatedAt)->toIso8601String() : null,
                    'count'      => $rolesCount,
                ],
                'permissions' => [
                    'updated_at' => $permissionsUpdatedAt ? \Carbon\Carbon::parse($permissionsUpdatedAt)->toIso8601String() : null,
                    'count'      => $permissionsCount,
                ],
                'users' => [
                    'updated_at' => $usersUpdatedAt ? \Carbon\Carbon::parse($usersUpdatedAt)->toIso8601String() : null,
                    'count'      => $usersCount,
                ],
                'entrepots' => [
                    'updated_at' => $entrepotsUpdatedAt ? \Carbon\Carbon::parse($entrepotsUpdatedAt)->toIso8601String() : null,
                    'count'      => $entrepotsCount,
                ],
                'categories_produits' => [
                    'updated_at' => $categoriesUpdatedAt ? \Carbon\Carbon::parse($categoriesUpdatedAt)->toIso8601String() : null,
                    'count'      => $categoriesCount,
                ],
                'produits' => [
                    'updated_at' => $produitsUpdatedAt ? \Carbon\Carbon::parse($produitsUpdatedAt)->toIso8601String() : null,
                    'count'      => $produitsCount,
                ],
                'variantes_produits' => [
                    'updated_at' => $variantesUpdatedAt ? \Carbon\Carbon::parse($variantesUpdatedAt)->toIso8601String() : null,
                    'count'      => $variantesCount,
                ],
                // stocks doit toujours être synchronisé APRÈS mouvements_stock (cause → effet)
                'mouvements_stock' => [
                    'updated_at' => $mouvementsUpdatedAt ? \Carbon\Carbon::parse($mouvementsUpdatedAt)->toIso8601String() : null,
                    'count'      => $mouvementsCount,
                ],
                'stocks' => [
                    'updated_at' => $stocksUpdatedAt ? \Carbon\Carbon::parse($stocksUpdatedAt)->toIso8601String() : null,
                    'count'      => $stocksCount,
                ],
                'clients' => [
                    'updated_at' => $clientsUpdatedAt ? \Carbon\Carbon::parse($clientsUpdatedAt)->toIso8601String() : null,
                    'count'      => $clientsCount,
                ],
                'sessions_caisse' => [
                    'updated_at' => $sessionsUpdatedAt ? \Carbon\Carbon::parse($sessionsUpdatedAt)->toIso8601String() : null,
                    'count'      => $sessionsCount,
                ],
                'ventes' => [
                    'updated_at' => $ventesUpdatedAt ? \Carbon\Carbon::parse($ventesUpdatedAt)->toIso8601String() : null,
                    'count'      => $ventesCount,
                ],
                'fournisseurs' => [
                    'updated_at' => $fournisseursUpdatedAt ? \Carbon\Carbon::parse($fournisseursUpdatedAt)->toIso8601String() : null,
                    'count'      => $fournisseursCount,
                ],
                'receptions_fournisseur' => [
                    'updated_at' => $receptionsUpdatedAt ? \Carbon\Carbon::parse($receptionsUpdatedAt)->toIso8601String() : null,
                    'count'      => $receptionsCount,
                ],
                'factures' => [
                    'updated_at' => $facturesUpdatedAt ? \Carbon\Carbon::parse($facturesUpdatedAt)->toIso8601String() : null,
                    'count'      => $facturesCount,
                ],
                'devis' => [
                    'updated_at' => $devisUpdatedAt ? \Carbon\Carbon::parse($devisUpdatedAt)->toIso8601String() : null,
                    'count'      => $devisCount,
                ],
                'categories_depense' => [
                    'updated_at' => $categoriesDepenseUpdatedAt ? \Carbon\Carbon::parse($categoriesDepenseUpdatedAt)->toIso8601String() : null,
                    'count'      => $categoriesDepenseCount,
                ],
                'depenses' => [
                    'updated_at' => $depensesUpdatedAt ? \Carbon\Carbon::parse($depensesUpdatedAt)->toIso8601String() : null,
                    'count'      => $depensesCount,
                ],
                'comptes_tresorerie' => [
                    'updated_at' => $comptesTresorerieUpdatedAt ? \Carbon\Carbon::parse($comptesTresorerieUpdatedAt)->toIso8601String() : null,
                    'count'      => $comptesTresorerieCount,
                ],
                'mouvements_tresorerie' => [
                    'updated_at' => $mouvementsTresorerieUpdatedAt ? \Carbon\Carbon::parse($mouvementsTresorerieUpdatedAt)->toIso8601String() : null,
                    'count'      => $mouvementsTresorerieCount,
                ],
                'declarations_tva' => [
                    'updated_at' => $declarationsTvaUpdatedAt ? \Carbon\Carbon::parse($declarationsTvaUpdatedAt)->toIso8601String() : null,
                    'count'      => $declarationsTvaCount,
                ],
                ...$immobilisations,
        ];

        if (! ($fonctionnalites['comptabilite'] ?? false)) {
            unset(
                $data['categories_depense'],
                $data['depenses'],
                $data['declarations_tva'],
                $data['immobilisations'],
            );
        }

        if (! ($fonctionnalites['tresorerie'] ?? false)) {
            unset($data['mouvements_tresorerie']);
        }

        if (! ($fonctionnalites['inventaire_physique'] ?? false)) {
            unset($data['inventaires'], $data['lignes_inventaire']);
        }

        return response()->json(['data' => $data]);
    }

    /**
     * POST /entreprise/sync/fournisseurs
     *
     * @deprecated ENDPOINT DESACTIVE (B9) - code mort, jamais appele par le frontend.
     *             Utilisez POST /entreprise/fournisseurs (REST standard).
     */
    public function syncFournisseurs(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'Endpoint desactive. Utilisez POST /entreprise/fournisseurs (REST standard).',
            'code'    => 'ENDPOINT_REMOVED',
        ], 410);
    }


    /**
     * POST /entreprise/sync/receptions-fournisseur
     *
     * @deprecated ENDPOINT DESACTIVE (B9) - bypasse MouvementStockService (pas de CMP ni stock_lots),
     *             et envoyait un champ `sens` inexistant sur mouvements_stock.
     *             Utilisez POST /entreprise/receptions-fournisseur (REST standard).
     */
    public function syncReceptionsFournisseur(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'Endpoint desactive. Utilisez POST /entreprise/receptions-fournisseur (REST standard).',
            'code'    => 'ENDPOINT_REMOVED',
        ], 410);
    }


    /**
     * POST /entreprise/sync/paiements-dette-fournisseur
     *
     * @deprecated ENDPOINT DESACTIVE (B9) - code mort, jamais appele par le frontend.
     *             Utilisez POST /entreprise/fournisseurs/{id}/paiements-dette (REST standard).
     */
    public function syncPaiementsDetteFournisseur(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'Endpoint desactive. Utilisez POST /entreprise/fournisseurs/{id}/paiements-dette (REST standard).',
            'code'    => 'ENDPOINT_REMOVED',
        ], 410);
    }

    /**
     * GET /entreprise/export-complet
     * Récupère toutes les données de la base de données associées à l'entreprise pour l'export.
     */
    public function exportComplet(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;

        $entreprises = DB::table('entreprises')->where('id', $entrepriseId)->get();
        $configurations = DB::table('configurations')->where('entreprise_id', $entrepriseId)->get();
        
        $roles = DB::table('roles')->where(function($query) use ($entrepriseId) {
            $query->where('est_systeme', true)
                  ->orWhere('entreprise_id', $entrepriseId);
        })->get();
        
        $roleIds = $roles->pluck('id')->toArray();
        $rolePermissions = DB::table('role_permissions')->whereIn('role_id', $roleIds)->get();
        
        $permissions = DB::table('permissions')->get();
        $users = DB::table('users')->where('entreprise_id', $entrepriseId)->get();
        $entrepots = DB::table('entrepots')->where('entreprise_id', $entrepriseId)->get();
        $categoriesProduits = DB::table('categories_produits')->where('entreprise_id', $entrepriseId)->get();
        
        $produits = DB::table('produits')->where('entreprise_id', $entrepriseId)->get();
        $produitIds = $produits->pluck('id')->toArray();
        
        $variantesProduits = DB::table('variantes_produits')->whereIn('produit_id', $produitIds)->get();
        $stocks = DB::table('stocks')->whereIn('produit_id', $produitIds)->get();
        
        $stockLots = DB::table('stock_lots')->where('entreprise_id', $entrepriseId)->get();
        $clients = DB::table('clients')->where('entreprise_id', $entrepriseId)->get();
        $fournisseurs = DB::table('fournisseurs')->where('entreprise_id', $entrepriseId)->get();
        $sessionsCaisse = DB::table('sessions_caisse')->where('entreprise_id', $entrepriseId)->get();
        
        $ventes = DB::table('ventes')->where('entreprise_id', $entrepriseId)->get();
        $venteIds = $ventes->pluck('id')->toArray();
        
        $lignesVente = DB::table('lignes_vente')->whereIn('vente_id', $venteIds)->get();
        $paiementsVente = DB::table('paiements_vente')->whereIn('vente_id', $venteIds)->get();
        
        $mouvementsStock = DB::table('mouvements_stock')->where('entreprise_id', $entrepriseId)->get();
        
        $entrepotIds = $entrepots->pluck('id')->toArray();
        $inclureInventairePhysique = $this->plans->aFonctionnalite((int) $entrepriseId, 'inventaire_physique');
        $inventaires = $inclureInventairePhysique
            ? DB::table('inventaires')->whereIn('entrepot_id', $entrepotIds)->get()
            : collect();
        $inventaireIds = $inventaires->pluck('id')->toArray();
        $lignesInventaire = $inclureInventairePhysique
            ? DB::table('lignes_inventaire')->whereIn('inventaire_id', $inventaireIds)->get()
            : collect();
        
        $receptionsFournisseur = DB::table('receptions_fournisseur')->where('entreprise_id', $entrepriseId)->get();
        $receptionIds = $receptionsFournisseur->pluck('id')->toArray();
        $paiementsDetteFournisseur = DB::table('paiements_dette_fournisseur')->whereIn('reception_fournisseur_id', $receptionIds)->get();

        // Cloisonné par le parent : `lignes_reception_fournisseur` ne porte pas
        // d'`entreprise_id`, et `$receptionIds` vient d'une requête déjà cloisonnée.
        //
        // Cette table est arrivée avec la migration du 2026-09-04 (B7). Avant elle,
        // le serveur ne conservait rien du détail des lignes — il fallait le
        // reconstituer depuis `mouvements_stock`, reconstruction fidèle seulement
        // tant qu'une ligne valait exactement un mouvement 'entree'. Les réceptions
        // antérieures ont été reprises par cette même migration : rien à rattraper ici.
        $lignesReceptionFournisseur = DB::table('lignes_reception_fournisseur')
            ->whereIn('reception_fournisseur_id', $receptionIds)
            ->orderBy('id')
            ->get();

        $factures = DB::table('factures')->where('entreprise_id', $entrepriseId)->get();
        $factureIds = $factures->pluck('id')->toArray();
        $lignesFacture = DB::table('lignes_facture')->whereIn('facture_id', $factureIds)->get();
        $paiementsFacture = DB::table('paiements_facture')->whereIn('facture_id', $factureIds)->get();
        
        $devis = DB::table('devis')->where('entreprise_id', $entrepriseId)->get();
        $devisIds = $devis->pluck('id')->toArray();
        $lignesDevis = DB::table('lignes_devis')->whereIn('devis_id', $devisIds)->get();

        $inclureComptabilite = $this->plans->aFonctionnalite((int) $entrepriseId, 'comptabilite');
        $inclureTresorerie = $this->plans->aFonctionnalite((int) $entrepriseId, 'tresorerie');
        $categoriesDepense = $inclureComptabilite
            ? DB::table('categories_depense')->where('entreprise_id', $entrepriseId)->get()
            : collect();
        $depenses = $inclureComptabilite
            ? DB::table('depenses')->where('entreprise_id', $entrepriseId)->get()
            : collect();
        // Les comptes restent exportés sur tous les plans : le POS en a besoin.
        $comptesTresorerie = DB::table('comptes_tresorerie')->where('entreprise_id', $entrepriseId)->get();
        $mouvementsTresorerie = $inclureTresorerie
            ? DB::table('mouvements_tresorerie')->where('entreprise_id', $entrepriseId)->get()
            : collect();
        $declarationsTva = $inclureComptabilite
            ? DB::table('declarations_tva')->where('entreprise_id', $entrepriseId)->get()
            : collect();
        $immobilisations = $inclureComptabilite
            ? DB::table('immobilisations')
                ->where('entreprise_id', $entrepriseId)
                ->get()
                ->map(function ($immobilisation) {
                    $immobilisation->amortissements_exists = DB::table('amortissements')
                        ->where('immobilisation_id', $immobilisation->id)
                        ->exists();

                    return $immobilisation;
                })
            : collect();

        return response()->json([
            'meta' => [
                'version' => '1.0',
                'type' => 'online',
                'exported_at' => now()->toIso8601String(),
                'entreprise_id' => $entrepriseId,
            ],
            'data' => [
                'entreprises' => $entreprises,
                'configurations' => $configurations,
                'roles' => $roles,
                'permissions' => $permissions,
                'role_permissions' => $rolePermissions,
                'users' => $users,
                'entrepots' => $entrepots,
                'categories_produits' => $categoriesProduits,
                'produits' => $produits,
                'variantes_produits' => $variantesProduits,
                'stocks' => $stocks,
                'stock_lots' => $stockLots,
                'clients' => $clients,
                'fournisseurs' => $fournisseurs,
                'sessions_caisse' => $sessionsCaisse,
                'ventes' => $ventes,
                'lignes_vente' => $lignesVente,
                'paiements_vente' => $paiementsVente,
                'mouvements_stock' => $mouvementsStock,
                'inventaires' => $inventaires,
                'lignes_inventaire' => $lignesInventaire,
                'receptions_fournisseur' => $receptionsFournisseur,
                'lignes_reception_fournisseur' => $lignesReceptionFournisseur,
                'paiements_dette_fournisseur' => $paiementsDetteFournisseur,
                'factures' => $factures,
                'lignes_facture' => $lignesFacture,
                'paiements_facture' => $paiementsFacture,
                'devis' => $devis,
                'lignes_devis' => $lignesDevis,
                'categories_depense' => $categoriesDepense,
                'depenses' => $depenses,
                'comptes_tresorerie' => $comptesTresorerie,
                'mouvements_tresorerie' => $mouvementsTresorerie,
                'declarations_tva' => $declarationsTva,
                'immobilisations' => $immobilisations,
            ],
        ]);
    }
}
