<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            // Utilisateurs
            ['code' => 'user.view', 'nom' => 'Voir les utilisateurs', 'module' => 'utilisateur'],
            ['code' => 'user.manage', 'nom' => 'Gérer les utilisateurs et rôles', 'module' => 'utilisateur'],

            // Produits
            ['code' => 'produit.view', 'nom' => 'Voir les produits', 'module' => 'produit'],
            ['code' => 'produit.create', 'nom' => 'Créer un produit', 'module' => 'produit'],
            ['code' => 'produit.update', 'nom' => 'Modifier un produit', 'module' => 'produit'],
            ['code' => 'produit.delete', 'nom' => 'Supprimer un produit', 'module' => 'produit'],
            ['code' => 'produit.manage', 'nom' => 'Gérer les catégories produits', 'module' => 'produit'],

            // Entrepôts
            ['code' => 'entrepot.view', 'nom' => 'Voir les entrepôts', 'module' => 'entrepot'],
            ['code' => 'entrepot.manage', 'nom' => 'Gérer les entrepôts', 'module' => 'entrepot'],

            // Stock
            ['code' => 'stock.view', 'nom' => 'Voir le stock', 'module' => 'stock'],
            ['code' => 'stock.create', 'nom' => 'Créer un mouvement de stock', 'module' => 'stock'],
            ['code' => 'stock.update', 'nom' => 'Modifier un mouvement de stock', 'module' => 'stock'],
            ['code' => 'stock.delete', 'nom' => 'Supprimer un mouvement de stock', 'module' => 'stock'],
            ['code' => 'stock.lot.merge', 'nom' => 'Fusionner des lots de stock', 'module' => 'stock'],

            // Rapports
            ['code' => 'report.view', 'nom' => 'Voir les rapports', 'module' => 'rapport'],

            // Journal d'activité
            ['code' => 'audit.view', 'nom' => 'Voir le journal d\'activité', 'module' => 'audit'],

            // Configuration
            ['code' => 'configuration.manage', 'nom' => 'Gérer la configuration entreprise', 'module' => 'configuration'],

            // Inventaires physiques
            ['code' => 'inventaire.view', 'nom' => 'Voir les inventaires', 'module' => 'inventaire'],
            ['code' => 'inventaire.create', 'nom' => 'Créer/saisir un inventaire', 'module' => 'inventaire'],
            ['code' => 'inventaire.valider', 'nom' => 'Valider un inventaire (génère les ajustements)', 'module' => 'inventaire'],

            // Clients
            ['code' => 'client.view', 'nom' => 'Voir les clients', 'module' => 'client'],
            ['code' => 'client.manage', 'nom' => 'Gérer les clients', 'module' => 'client'],

            // Ventes
            ['code' => 'vente.view', 'nom' => 'Voir les ventes', 'module' => 'vente'],
            ['code' => 'vente.create', 'nom' => 'Créer une vente / encaisser', 'module' => 'vente'],
            ['code' => 'vente.annuler', 'nom' => 'Créer un avoir / annuler une vente', 'module' => 'vente'],

            // Caisse
            ['code' => 'caisse.manage', 'nom' => 'Gérer les sessions de caisse', 'module' => 'caisse'],

            // Fournisseurs
            ['code' => 'fournisseur.view', 'nom' => 'Voir les fournisseurs', 'module' => 'fournisseur'],
            ['code' => 'fournisseur.manage', 'nom' => 'Gérer les fournisseurs', 'module' => 'fournisseur'],

            // Réceptions fournisseurs
            ['code' => 'reception.view', 'nom' => 'Voir les réceptions fournisseur', 'module' => 'fournisseur'],
            ['code' => 'reception.create', 'nom' => 'Enregistrer une réception fournisseur', 'module' => 'fournisseur'],
            ['code' => 'reception.paiement', 'nom' => 'Enregistrer un paiement fournisseur', 'module' => 'fournisseur'],

            // Factures
            ['code' => 'facture.view', 'nom' => 'Voir les factures', 'module' => 'facturation'],
            ['code' => 'facture.manage', 'nom' => 'Gérer les factures', 'module' => 'facturation'],

            // Devis
            ['code' => 'devis.view', 'nom' => 'Voir les devis', 'module' => 'facturation'],
            ['code' => 'devis.manage', 'nom' => 'Gérer les devis', 'module' => 'facturation'],

            // Assistant IA
            ['code' => 'ai.chat', 'nom' => 'Accès à l\'assistant IA', 'module' => 'ia'],

            // Finances & Dépenses
            ['code' => 'depense.view', 'nom' => 'Voir les dépenses et charges', 'module' => 'finance'],
            ['code' => 'depense.manage', 'nom' => 'Créer, modifier ou annuler des dépenses', 'module' => 'finance'],
            ['code' => 'tresorerie.view', 'nom' => 'Consulter les comptes et mouvements de trésorerie', 'module' => 'finance'],
            ['code' => 'tresorerie.manage', 'nom' => 'Gérer la trésorerie et effectuer des virements', 'module' => 'finance'],
            ['code' => 'tva.view', 'nom' => 'Consulter les déclarations de TVA', 'module' => 'finance'],
            ['code' => 'tva.manage', 'nom' => 'Générer, déposer et payer les déclarations de TVA', 'module' => 'finance'],
            ['code' => 'immobilisation.view', 'nom' => 'Consulter les immobilisations et les amortissements', 'module' => 'finance'],
            ['code' => 'immobilisation.manage', 'nom' => 'Gérer les immobilisations et enregistrer les dotations', 'module' => 'finance'],
            ['code' => 'exercice.view', 'nom' => 'Consulter les exercices et leurs états financiers', 'module' => 'finance'],
            ['code' => 'exercice.manage', 'nom' => 'Gérer les soldes, ouvrir et clôturer les exercices comptables', 'module' => 'finance'],
        ];

        foreach ($permissions as $permission) {
            Permission::updateOrCreate(
                ['code' => $permission['code']],
                $permission
            );
        }
    }
}
