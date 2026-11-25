<?php

namespace App\Http\Controllers\Api\Entreprise\Sync;

use App\Http\Controllers\Controller;
use App\Models\Configuration;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Entrepot;
use App\Models\CategorieProduit;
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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SyncController extends Controller
{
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

        // 14. Réceptions fournisseurs (created_at — immuable)
        $receptionsQuery = ReceptionFournisseur::where('entreprise_id', $entrepriseId);
        $receptionsUpdatedAt = $receptionsQuery->max('created_at');
        $receptionsCount = $receptionsQuery->count();

        // 15. Factures
        $facturesQuery = Facture::where('entreprise_id', $entrepriseId);
        $facturesUpdatedAt = $facturesQuery->max('updated_at');
        $facturesCount = $facturesQuery->count();

        // 16. Devis
        $devisQuery = Devis::where('entreprise_id', $entrepriseId);
        $devisUpdatedAt = $devisQuery->max('updated_at');
        $devisCount = $devisQuery->count();

        return response()->json([
            'data' => [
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
            ],
        ]);
    }

    /**
     * POST /entreprise/sync/fournisseurs
     * Synchronise les fournisseurs créés en mode offline
     */
    public function syncFournisseurs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fournisseurs' => 'required|array',
            'fournisseurs.*.id_local' => 'required|string',
            'fournisseurs.*.nom' => 'required|string|max:150',
            'fournisseurs.*.telephone' => 'nullable|string|max:20',
            'fournisseurs.*.email' => 'nullable|email|max:150',
            'fournisseurs.*.adresse' => 'nullable|string',
            'fournisseurs.*.actif' => 'required|boolean',
            'fournisseurs.*.created_at' => 'required|date',
        ]);

        $results = [];
        $entrepriseId = $request->user()->entreprise_id;

        foreach ($validated['fournisseurs'] as $fournisseurData) {
            try {
                $fournisseur = Fournisseur::create([
                    'entreprise_id' => $entrepriseId,
                    'nom' => $fournisseurData['nom'],
                    'telephone' => $fournisseurData['telephone'] ?? null,
                    'email' => $fournisseurData['email'] ?? null,
                    'adresse' => $fournisseurData['adresse'] ?? null,
                    'actif' => $fournisseurData['actif'],
                    'created_at' => $fournisseurData['created_at'],
                    'updated_at' => now(),
                ]);

                $results[] = [
                    'id_local' => $fournisseurData['id_local'],
                    'id_distant' => $fournisseur->id,
                    'success' => true,
                ];
            } catch (\Exception $e) {
                $results[] = [
                    'id_local' => $fournisseurData['id_local'],
                    'success' => false,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return response()->json(['data' => $results]);
    }

    /**
     * POST /entreprise/sync/receptions-fournisseur
     * Synchronise les réceptions fournisseurs créées en mode offline
     */
    public function syncReceptionsFournisseur(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'receptions' => 'required|array',
            'receptions.*.id_local' => 'required|string',
            'receptions.*.fournisseur_id' => ['required', 'integer', new ExisteDansEntreprise('fournisseurs')],
            'receptions.*.entrepot_id' => ['required', 'integer', new ExisteDansEntreprise('entrepots')],
            'receptions.*.reference_facture' => 'nullable|string|max:150',
            'receptions.*.remise' => 'nullable|numeric|min:0',
            'receptions.*.montant_total' => 'required|numeric|min:0',
            'receptions.*.statut_paiement' => 'required|in:payee,partielle,impayee',
            'receptions.*.montant_paye' => 'required|numeric|min:0',
            // `user_id` n'est plus accepté du client (B5) : l'auteur d'une réception
            // est le porteur du token, pas un identifiant que la requête choisit.
            'receptions.*.created_at' => 'required|date',
            'receptions.*.lignes' => 'required|array',
            'receptions.*.lignes.*.produit_id' => ['required', 'integer', new ExisteDansEntreprise('produits')],
            'receptions.*.lignes.*.variante_id' => ['nullable', 'integer', new ExisteDansEntreprise('variantes_produits')],
            'receptions.*.lignes.*.quantite' => 'required|integer|min:1',
            'receptions.*.lignes.*.prix_achat_unitaire' => 'required|numeric|min:0',
        ]);

        $results = [];
        $entrepriseId = $request->user()->entreprise_id;
        $userId = $request->user()->id;

        foreach ($validated['receptions'] as $receptionData) {
            try {
                $reception = ReceptionFournisseur::create([
                    'entreprise_id' => $entrepriseId,
                    'fournisseur_id' => $receptionData['fournisseur_id'],
                    'entrepot_id' => $receptionData['entrepot_id'],
                    'reference_facture' => $receptionData['reference_facture'] ?? null,
                    'remise' => $receptionData['remise'] ?? 0,
                    'montant_total' => $receptionData['montant_total'],
                    'statut_paiement' => $receptionData['statut_paiement'],
                    'montant_paye' => $receptionData['montant_paye'],
                    'user_id' => $userId,
                    'created_at' => $receptionData['created_at'],
                ]);

                // Créer les mouvements de stock pour chaque ligne
                foreach ($receptionData['lignes'] as $ligne) {
                    // Le détail de la ligne est persisté depuis B7. Ce chemin
                    // d'écriture ne passe pas par `ReceptionFournisseurService`,
                    // il doit donc l'écrire lui-même — sans quoi une réception
                    // arrivée par cet endpoint aurait des mouvements mais aucune
                    // ligne, et la divergence de schéma reviendrait par là.
                    // `created_at` vient de la charge utile, comme la réception et
                    // le mouvement ci-dessous, pour que les trois portent la date
                    // de la saisie hors-ligne et non celle de la synchronisation.
                    LigneReceptionFournisseur::create([
                        'reception_fournisseur_id' => $reception->id,
                        'produit_id'               => $ligne['produit_id'],
                        'variante_id'              => $ligne['variante_id'] ?? null,
                        'quantite'                 => $ligne['quantite'],
                        'prix_achat_unitaire'      => $ligne['prix_achat_unitaire'],
                        'created_at'               => $receptionData['created_at'],
                    ]);

                    MouvementStock::create([
                        'entreprise_id' => $entrepriseId,
                        'produit_id' => $ligne['produit_id'],
                        'variante_id' => $ligne['variante_id'] ?? null,
                        'entrepot_id' => $receptionData['entrepot_id'],
                        'type' => 'entree',
                        'quantite' => $ligne['quantite'],
                        'sens' => 'positif',
                        'prix_achat_unitaire' => $ligne['prix_achat_unitaire'],
                        'motif' => "Réception fournisseur" . ($receptionData['reference_facture'] ? " - {$receptionData['reference_facture']}" : ''),
                        'source_type' => 'reception_fournisseur',
                        'source_id' => $reception->id,
                        'user_id' => $userId,
                        'created_at' => $receptionData['created_at'],
                    ]);
                }

                $results[] = [
                    'id_local' => $receptionData['id_local'],
                    'id_distant' => $reception->id,
                    'success' => true,
                ];
            } catch (\Exception $e) {
                $results[] = [
                    'id_local' => $receptionData['id_local'],
                    'success' => false,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return response()->json(['data' => $results]);
    }

    /**
     * POST /entreprise/sync/paiements-dette-fournisseur
     * Synchronise les paiements de dettes fournisseurs créés en mode offline
     */
    public function syncPaiementsDetteFournisseur(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'paiements' => 'required|array',
            'paiements.*.id_local' => 'required|string',
            'paiements.*.reception_fournisseur_id' => ['required', 'integer', new ExisteDansEntreprise('receptions_fournisseur')],
            'paiements.*.montant' => 'required|numeric|min:0.01',
            'paiements.*.mode_paiement' => 'required|in:especes,mobile_money,carte,virement',
            'paiements.*.date_paiement' => 'required|date|before_or_equal:today',
            'paiements.*.reference' => 'nullable|string|max:150',
            // `user_id` n'est plus accepté du client (B5) : voir syncReceptionsFournisseur.
            'paiements.*.created_at' => 'required|date',
        ]);

        $results = [];
        $userId = $request->user()->id;

        foreach ($validated['paiements'] as $paiementData) {
            try {
                $paiement = \App\Models\PaiementDetteFournisseur::create([
                    'reception_fournisseur_id' => $paiementData['reception_fournisseur_id'],
                    'montant' => $paiementData['montant'],
                    'mode_paiement' => $paiementData['mode_paiement'],
                    'date_paiement' => $paiementData['date_paiement'],
                    'reference' => $paiementData['reference'] ?? null,
                    'user_id' => $userId,
                    'created_at' => $paiementData['created_at'],
                ]);

                // Recalculer le statut de paiement de la réception
                $reception = ReceptionFournisseur::find($paiementData['reception_fournisseur_id']);
                if ($reception) {
                    $montantPaye = $reception->paiements()->sum('montant');
                    $statut = match (true) {
                        $montantPaye >= $reception->montant_total => 'payee',
                        $montantPaye > 0 => 'partielle',
                        default => 'impayee',
                    };
                    $reception->update(['montant_paye' => $montantPaye, 'statut_paiement' => $statut]);
                }

                $results[] = [
                    'id_local' => $paiementData['id_local'],
                    'id_distant' => $paiement->id,
                    'success' => true,
                ];
            } catch (\Exception $e) {
                $results[] = [
                    'id_local' => $paiementData['id_local'],
                    'success' => false,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return response()->json(['data' => $results]);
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
        $inventaires = DB::table('inventaires')->whereIn('entrepot_id', $entrepotIds)->get();
        $inventaireIds = $inventaires->pluck('id')->toArray();
        $lignesInventaire = DB::table('lignes_inventaire')->whereIn('inventaire_id', $inventaireIds)->get();
        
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
            ],
        ]);
    }
}
