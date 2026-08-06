<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Carbon\Carbon;

/**
 * DemoCompletSeeder
 *
 * Seeder complet pour simuler un environnement de production réel :
 * - 1 entreprise + config + 2 entrepôts
 * - 1 admin (user@gmail.com / password)
 * - 2 catégories de produits, 6 produits
 * - 30 clients, 15 fournisseurs
 * - ~60 réceptions fournisseur (avec paiements variés)
 * - ~200 ventes (payées, partielles, impayées)
 * - Mouvements de stock cohérents (entrées, sorties, ajustements)
 *
 * Usage : php artisan db:seed --class=DemoCompletSeeder
 */
class DemoCompletSeeder extends Seeder
{
    private int $entrepriseId;
    private int $entrepotPrincipalId;
    private int $entrepotSecondaireId;
    private int $adminId;
    private array $produitIds = [];
    private array $clientIds = [];
    private array $fournisseurIds = [];

    public function run(): void
    {
        $this->command->info('🚀 Démarrage du seeder complet de démonstration...');

        DB::statement('SET FOREIGN_KEY_CHECKS=0;');
        $this->nettoyerDonnees();
        DB::statement('SET FOREIGN_KEY_CHECKS=1;');

        $this->creerEntrepriseEtConfig();
        $this->creerAdmin();
        $this->creerCategoriesEtProduits();
        $this->creerClients();
        $this->creerFournisseurs();
        $this->creerReceptions();
        $this->creerVentes();
        $this->creerMouvementsAjustement();

        $this->command->info('✅ Seeder complet terminé avec succès !');
        $this->command->table(
            ['Entité', 'Données créées'],
            [
                ['Entreprise', 1],
                ['Entrepôts', 2],
                ['Utilisateur admin', 'user@gmail.com / password'],
                ['Catégories', 2],
                ['Produits', 6],
                ['Clients', 30],
                ['Fournisseurs', 15],
                ['Réceptions', '~60 sur 6 mois'],
                ['Ventes', '~200 sur 6 mois'],
            ]
        );
    }

    // =========================================================================
    // NETTOYAGE
    // =========================================================================

    private function nettoyerDonnees(): void
    {
        $this->command->info('🗑️  Nettoyage des données de démonstration existantes...');

        // Supprimer l'entreprise de démo précédente et tout ce qui y est lié (cascade)
        $ancienneEntreprise = DB::table('entreprises')
            ->where('email', 'contact@boutiquecentrale.bf')
            ->first();

        if ($ancienneEntreprise) {
            $eid = $ancienneEntreprise->id;

            // Supprimer dans l'ordre (FK)
            DB::table('paiements_dette_fournisseur')
                ->whereIn('reception_fournisseur_id',
                    DB::table('receptions_fournisseur')->where('entreprise_id', $eid)->pluck('id')
                )->delete();
            DB::table('paiements_vente')
                ->whereIn('vente_id',
                    DB::table('ventes')->where('entreprise_id', $eid)->pluck('id')
                )->delete();
            DB::table('lignes_vente')
                ->whereIn('vente_id',
                    DB::table('ventes')->where('entreprise_id', $eid)->pluck('id')
                )->delete();
            DB::table('ventes')->where('entreprise_id', $eid)->delete();
            DB::table('receptions_fournisseur')->where('entreprise_id', $eid)->delete();
            DB::table('mouvements_stock')->where('entreprise_id', $eid)->delete();
            DB::table('stock_lots')->where('entreprise_id', $eid)->delete();
            DB::table('stocks')
                ->whereIn('produit_id',
                    DB::table('produits')->where('entreprise_id', $eid)->pluck('id')
                )->delete();
            DB::table('sessions_caisse')->where('entreprise_id', $eid)->delete();
            DB::table('clients')->where('entreprise_id', $eid)->delete();
            DB::table('fournisseurs')->where('entreprise_id', $eid)->delete();
            DB::table('produits')->where('entreprise_id', $eid)->delete();
            DB::table('categories_produits')->where('entreprise_id', $eid)->delete();
            DB::table('entrepots')->where('entreprise_id', $eid)->delete();
            DB::table('users')->where('entreprise_id', $eid)->delete();
            DB::table('configurations')->where('entreprise_id', $eid)->delete();
            DB::table('entreprises')->where('id', $eid)->delete();

            $this->command->info('  ✓ Ancienne entreprise de démo supprimée');
        } else {
            $this->command->info('  ✓ Aucune donnée de démo précédente trouvée');
        }

        // Supprimer systématiquement l'utilisateur user@gmail.com s'il existe déjà sur une autre entreprise
        DB::table('users')->where('email', 'user@gmail.com')->delete();
    }

    // =========================================================================
    // ENTREPRISE & CONFIG
    // =========================================================================

    private function creerEntrepriseEtConfig(): void
    {
        $this->command->info('🏢 Création d\'une nouvelle entreprise de démonstration...');

        // Toujours créer une nouvelle entreprise dédiée à la démo
        $this->entrepriseId = DB::table('entreprises')->insertGetId([
            'nom'        => 'Boutique Centrale SARL',
            'adresse'    => 'Avenue Kwamé N\'Krumah, Ouagadougou',
            'telephone'  => '+22625000000',
            'email'      => 'contact@boutiquecentrale.bf',
            'actif'      => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('configurations')->insert([
            'entreprise_id'                       => $this->entrepriseId,
            'mode_authentification_hors_ligne'    => 'souple',
            'duree_tolerance_token_expire_heures' => 24,
            'devise_defaut'                       => 'XOF',
            'format_date'                         => 'DD/MM/YYYY',
            'seuil_alerte_stock_defaut'           => 5,
            'methode_valorisation_stock'          => 'CMP',
            'autoriser_stock_negatif'             => false,
            'sessions_caisse_obligatoires'        => false,
            'prefixe_numero_vente'                => 'VTE',
            'gestion_clients_activee'             => true,
            'created_at'                          => now(),
            'updated_at'                          => now(),
        ]);

        // Entrepôt principal de la nouvelle entreprise
        $this->entrepotPrincipalId = DB::table('entrepots')->insertGetId([
            'entreprise_id' => $this->entrepriseId,
            'nom'           => 'Entrepôt Principal',
            'adresse'       => 'Secteur 4, Ouagadougou',
            'est_principal' => true,
            'actif'         => true,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        // Entrepôt secondaire
        $this->entrepotSecondaireId = DB::table('entrepots')->insertGetId([
            'entreprise_id' => $this->entrepriseId,
            'nom'           => 'Entrepôt Secondaire',
            'adresse'       => 'Secteur 15, Ouagadougou',
            'est_principal' => false,
            'actif'         => true,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        $this->command->info("  ✓ Entreprise créée (ID: {$this->entrepriseId}) avec 2 entrepôts");
    }

    // =========================================================================
    // ADMIN
    // =========================================================================

    private function creerAdmin(): void
    {
        $this->command->info('👤 Création de l\'administrateur (user@gmail.com / password)...');

        $roleAdmin = DB::table('roles')->where('slug', 'admin')->first();

        if (!$roleAdmin) {
            throw new \RuntimeException(
                'Le rôle admin est introuvable. Lancez d\'abord : php artisan db:seed --class=RoleSeeder'
            );
        }

        $this->adminId = DB::table('users')->insertGetId([
            'entreprise_id' => $this->entrepriseId,
            'role_id'       => $roleAdmin->id,
            'nom'           => 'Admin',
            'prenom'        => 'Principal',
            'email'         => 'user@gmail.com',
            'telephone'     => '+22670123456',
            'password'      => Hash::make('password'),
            'actif'         => true,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }

    // =========================================================================
    // CATÉGORIES & PRODUITS
    // =========================================================================

    private function creerCategoriesEtProduits(): void
    {
        $this->command->info('📦 Création des catégories et produits...');

        $cat1 = DB::table('categories_produits')->insertGetId([
            'entreprise_id' => $this->entrepriseId,
            'nom'           => 'Électronique',
            'description'   => 'Téléphones, accessoires électroniques et gadgets',
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        $cat2 = DB::table('categories_produits')->insertGetId([
            'entreprise_id' => $this->entrepriseId,
            'nom'           => 'Alimentation & Boissons',
            'description'   => 'Produits alimentaires, boissons et denrées de base',
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        $produits = [
            [
                'categorie_id'       => $cat1,
                'nom'                => 'Smartphone Android 4G',
                'description'        => 'Téléphone Android 4G, 64Go, double SIM',
                'code_barre'         => 'ELEC-001',
                'unite_mesure'       => 'pièce',
                'prix_achat'         => 45000,
                'prix_vente'         => 65000,
                'seuil_alerte_stock' => 5,
            ],
            [
                'categorie_id'       => $cat1,
                'nom'                => 'Écouteurs Bluetooth',
                'description'        => 'Écouteurs sans fil avec réduction de bruit active',
                'code_barre'         => 'ELEC-002',
                'unite_mesure'       => 'pièce',
                'prix_achat'         => 8000,
                'prix_vente'         => 15000,
                'seuil_alerte_stock' => 10,
            ],
            [
                'categorie_id'       => $cat1,
                'nom'                => 'Chargeur USB-C 65W',
                'description'        => 'Chargeur rapide USB-C 65W, compatible multi-marques',
                'code_barre'         => 'ELEC-003',
                'unite_mesure'       => 'pièce',
                'prix_achat'         => 3500,
                'prix_vente'         => 7000,
                'seuil_alerte_stock' => 15,
            ],
            [
                'categorie_id'       => $cat2,
                'nom'                => 'Riz Local 25kg',
                'description'        => 'Sac de riz local 25 kilogrammes, qualité premium',
                'code_barre'         => 'ALIM-001',
                'unite_mesure'       => 'sac',
                'prix_achat'         => 12000,
                'prix_vente'         => 16000,
                'seuil_alerte_stock' => 20,
            ],
            [
                'categorie_id'       => $cat2,
                'nom'                => 'Huile Végétale 5L',
                'description'        => 'Bidon d\'huile végétale raffinée 5 litres',
                'code_barre'         => 'ALIM-002',
                'unite_mesure'       => 'bidon',
                'prix_achat'         => 4500,
                'prix_vente'         => 6500,
                'seuil_alerte_stock' => 25,
            ],
            [
                'categorie_id'       => $cat2,
                'nom'                => 'Sucre en Poudre 1kg',
                'description'        => 'Sachet de sucre blanc en poudre 1 kilogramme',
                'code_barre'         => 'ALIM-003',
                'unite_mesure'       => 'sachet',
                'prix_achat'         => 600,
                'prix_vente'         => 900,
                'seuil_alerte_stock' => 50,
            ],
        ];

        foreach ($produits as $data) {
            $produitId = DB::table('produits')->insertGetId([
                'entreprise_id'      => $this->entrepriseId,
                'categorie_id'       => $data['categorie_id'],
                'nom'                => $data['nom'],
                'description'        => $data['description'],
                'code_barre'         => $data['code_barre'],
                'unite_mesure'       => $data['unite_mesure'],
                'prix_achat'         => $data['prix_achat'],
                'prix_vente'         => $data['prix_vente'],
                'seuil_alerte_stock' => $data['seuil_alerte_stock'],
                'a_variantes'        => false,
                'actif'              => true,
                'created_at'         => now(),
                'updated_at'         => now(),
            ]);

            $this->produitIds[] = [
                'id'         => $produitId,
                'prix_achat' => $data['prix_achat'],
                'prix_vente' => $data['prix_vente'],
                'nom'        => $data['nom'],
            ];

            // Stock initial à 0 dans les deux entrepôts
            foreach ([$this->entrepotPrincipalId, $this->entrepotSecondaireId] as $entrepotId) {
                DB::table('stocks')->insert([
                    'produit_id'   => $produitId,
                    'variante_id'  => null,
                    'entrepot_id'  => $entrepotId,
                    'quantite'     => 0,
                    'seuil_alerte' => $data['seuil_alerte_stock'],
                    'created_at'   => now(),
                    'updated_at'   => now(),
                ]);
            }
        }

        $this->command->info('  ✓ 6 produits créés dans 2 catégories');
    }

    // =========================================================================
    // CLIENTS
    // =========================================================================

    private function creerClients(): void
    {
        $this->command->info('👥 Création des 30 clients...');

        $noms = [
            'Ouédraogo Issouf', 'Traoré Aminata', 'Kaboré Jean-Baptiste',
            'Sawadogo Fatoumata', 'Compaoré Adama', 'Zongo Mariam',
            'Belem Seydou', 'Coulibaly Aïssata', 'Diallo Moussa',
            'Tapsoba Rasmané', 'Nikiema Justine', 'Zida Augustin',
            'Kinda Nadège', 'Yonli Boureima', 'Tiendrebeogo Clarisse',
            'Bamogo Patrice', 'Guira Salimata', 'Ouali Théophile',
            'Ilboudo Sabine', 'Savadogo Daouda', 'Kafando Rosine',
            'Kiendrebeogo Luc', 'Nabé Christine', 'Drabo Mahamadi',
            'Ouattara Sylvie', 'Sanogo Ibrahim', 'Kombassere Awa',
            'Pafadnam Roger', 'Bonkoungou Euphrasie', 'Zoungrana Gilles',
        ];

        foreach ($noms as $i => $nom) {
            $slug = strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $nom));
            $slug = preg_replace('/[^a-z0-9]/', '_', $slug);

            $clientId = DB::table('clients')->insertGetId([
                'entreprise_id' => $this->entrepriseId,
                'nom'           => $nom,
                'telephone'     => '+2267' . str_pad(($i + 1) * 100000, 7, '0', STR_PAD_LEFT),
                'email'         => $slug . '@example.bf',
                'adresse'       => 'Secteur ' . rand(1, 30) . ', Ouagadougou',
                'limite_credit' => rand(0, 1) ? rand(50000, 500000) : null,
                'actif'         => true,
                'created_at'    => now()->subDays(rand(30, 365)),
                'updated_at'    => now(),
            ]);

            $this->clientIds[] = $clientId;
        }

        $this->command->info('  ✓ 30 clients créés');
    }

    // =========================================================================
    // FOURNISSEURS
    // =========================================================================

    private function creerFournisseurs(): void
    {
        $this->command->info('🏭 Création des 15 fournisseurs...');

        $fournisseurs = [
            ['nom' => 'TechImport SARL',          'tel' => '+22625100001', 'email' => 'contact@techimport.bf'],
            ['nom' => 'ElecDistrib BF',            'tel' => '+22625100002', 'email' => 'ventes@elecdistrib.bf'],
            ['nom' => 'GlobalGadgets CI',          'tel' => '+22625100003', 'email' => 'info@globalgadgets.ci'],
            ['nom' => 'Afritech Trading',          'tel' => '+22625100004', 'email' => 'trade@afritech.com'],
            ['nom' => 'MobileZone SN',             'tel' => '+22625100005', 'email' => 'vente@mobilezone.sn'],
            ['nom' => 'AgriGrain SARL',            'tel' => '+22625200001', 'email' => 'contact@agrigrain.bf'],
            ['nom' => 'Céréales du Sahel',         'tel' => '+22625200002', 'email' => 'info@cereales-sahel.bf'],
            ['nom' => 'Huilerie Centrale BF',      'tel' => '+22625200003', 'email' => 'vente@huilerie-bf.com'],
            ['nom' => 'Sucrier du Faso',           'tel' => '+22625200004', 'email' => 'commandes@sucrierfaso.bf'],
            ['nom' => 'Produits SOMDIAA',          'tel' => '+22625200005', 'email' => 'direction@somdiaa.bf'],
            ['nom' => 'Import General Trading',    'tel' => '+22625300001', 'email' => 'trade@igt.com'],
            ['nom' => 'West Africa Distribution',  'tel' => '+22625300002', 'email' => 'vente@wad.bf'],
            ['nom' => 'Grossiste Alimentation BF', 'tel' => '+22625300003', 'email' => 'gros@alimentationbf.com'],
            ['nom' => 'TechnoSupply GH',           'tel' => '+22625300004', 'email' => 'supply@technogh.com'],
            ['nom' => 'African Goods Mall',        'tel' => '+22625300005', 'email' => 'mall@africangoods.net'],
        ];

        foreach ($fournisseurs as $data) {
            $fournisseurId = DB::table('fournisseurs')->insertGetId([
                'entreprise_id' => $this->entrepriseId,
                'nom'           => $data['nom'],
                'telephone'     => $data['tel'],
                'email'         => $data['email'],
                'adresse'       => 'Zone commerciale, Ouagadougou',
                'actif'         => true,
                'created_at'    => now()->subDays(rand(60, 400)),
                'updated_at'    => now(),
            ]);

            $this->fournisseurIds[] = $fournisseurId;
        }

        $this->command->info('  ✓ 15 fournisseurs créés');
    }

    // =========================================================================
    // RÉCEPTIONS FOURNISSEUR
    // =========================================================================

    private function creerReceptions(): void
    {
        $this->command->info('📥 Création des réceptions fournisseur (~60 sur 6 mois)...');

        $totalReceptions = 0;

        for ($mois = 6; $mois >= 0; $mois--) {
            $nbReceptions = rand(8, 12);

            for ($r = 0; $r < $nbReceptions; $r++) {
                $dateReception = now()
                    ->subMonths($mois)
                    ->subDays(rand(0, 27))
                    ->startOfDay()
                    ->addHours(rand(8, 17));

                $fournisseurId = $this->fournisseurIds[array_rand($this->fournisseurIds)];
                $nbProduitsCmds = rand(1, 3);
                $indices = (array) array_rand($this->produitIds, min($nbProduitsCmds, count($this->produitIds)));

                $montantBrut  = 0;
                $lignesRecept = [];

                foreach ($indices as $idx) {
                    $produit   = $this->produitIds[$idx];
                    $quantite  = rand(10, 100);
                    $variation = rand(95, 105) / 100;
                    $prixAchat = round($produit['prix_achat'] * $variation, 2);
                    $montantBrut += $quantite * $prixAchat;

                    $lignesRecept[] = [
                        'produit_id' => $produit['id'],
                        'quantite'   => $quantite,
                        'prix_achat' => $prixAchat,
                    ];
                }

                $remise       = rand(0, 3) === 0 ? round($montantBrut * rand(2, 8) / 100, 2) : 0;
                $montantTotal = round($montantBrut - $remise, 2);

                $statutPaiement = $this->tirerStatutPaiement($mois);
                $montantPaye    = $this->calculerMontantPaye($montantTotal, $statutPaiement);

                $entrepotReception = rand(0, 4) === 0
                    ? $this->entrepotSecondaireId
                    : $this->entrepotPrincipalId;

                $receptionId = DB::table('receptions_fournisseur')->insertGetId([
                    'entreprise_id'     => $this->entrepriseId,
                    'fournisseur_id'    => $fournisseurId,
                    'entrepot_id'       => $entrepotReception,
                    'reference_facture' => 'FAC-' . strtoupper(substr(md5(uniqid()), 0, 8)),
                    'remise'            => $remise,
                    'montant_total'     => $montantTotal,
                    'statut_paiement'   => $statutPaiement,
                    'montant_paye'      => $montantPaye,
                    'user_id'           => $this->adminId,
                    'created_at'        => $dateReception,
                ]);

                $this->creerPaiementsDetteFournisseur(
                    $receptionId,
                    $montantTotal,
                    $montantPaye,
                    $statutPaiement,
                    $dateReception
                );

                foreach ($lignesRecept as $ligne) {
                    $this->creerMouvementEntree(
                        $ligne['produit_id'],
                        $entrepotReception,
                        $ligne['quantite'],
                        $ligne['prix_achat'],
                        $receptionId,
                        $dateReception
                    );
                }

                $totalReceptions++;
            }
        }

        $this->command->info("  ✓ {$totalReceptions} réceptions créées");
    }

    private function creerPaiementsDetteFournisseur(
        int $receptionId,
        float $montantTotal,
        float $montantPaye,
        string $statut,
        Carbon $dateReception
    ): void {
        if ($statut === 'impayee') return;

        $modes = ['especes', 'mobile_money', 'virement', 'carte'];

        if ($statut === 'payee') {
            if (rand(0, 1)) {
                // Paiement unique
                DB::table('paiements_dette_fournisseur')->insert([
                    'reception_fournisseur_id' => $receptionId,
                    'montant'                  => $montantTotal,
                    'mode_paiement'            => $modes[array_rand($modes)],
                    'date_paiement'            => $dateReception->copy()->addDays(rand(0, 3))->toDateString(),
                    'reference'                => 'PAY-' . strtoupper(substr(md5(uniqid()), 0, 6)),
                    'user_id'                  => $this->adminId,
                    'created_at'               => now(),
                ]);
            } else {
                // 2 paiements échelonnés
                $premier = round($montantTotal * rand(40, 70) / 100, 2);
                $second  = $montantTotal - $premier;

                DB::table('paiements_dette_fournisseur')->insert([
                    'reception_fournisseur_id' => $receptionId,
                    'montant'                  => $premier,
                    'mode_paiement'            => $modes[array_rand($modes)],
                    'date_paiement'            => $dateReception->copy()->toDateString(),
                    'reference'                => 'PAY-' . strtoupper(substr(md5(uniqid()), 0, 6)),
                    'user_id'                  => $this->adminId,
                    'created_at'               => now(),
                ]);
                DB::table('paiements_dette_fournisseur')->insert([
                    'reception_fournisseur_id' => $receptionId,
                    'montant'                  => $second,
                    'mode_paiement'            => $modes[array_rand($modes)],
                    'date_paiement'            => $dateReception->copy()->addDays(rand(5, 20))->toDateString(),
                    'reference'                => 'PAY-' . strtoupper(substr(md5(uniqid()), 0, 6)),
                    'user_id'                  => $this->adminId,
                    'created_at'               => now(),
                ]);
            }
        } else {
            // partielle : un seul versement partiel
            DB::table('paiements_dette_fournisseur')->insert([
                'reception_fournisseur_id' => $receptionId,
                'montant'                  => $montantPaye,
                'mode_paiement'            => $modes[array_rand($modes)],
                'date_paiement'            => $dateReception->copy()->addDays(rand(0, 7))->toDateString(),
                'reference'                => 'PAY-' . strtoupper(substr(md5(uniqid()), 0, 6)),
                'user_id'                  => $this->adminId,
                'created_at'               => now(),
            ]);
        }
    }

    // =========================================================================
    // VENTES
    // =========================================================================

    private function creerVentes(): void
    {
        $this->command->info('🛒 Création des ventes (~200 sur 6 mois)...');

        $totalVentes  = 0;

        for ($mois = 6; $mois >= 0; $mois--) {
            $nbVentes = rand(25, 35);

            for ($v = 0; $v < $nbVentes; $v++) {
                $dateVente = now()
                    ->subMonths($mois)
                    ->subDays(rand(0, 27))
                    ->startOfDay()
                    ->addHours(rand(8, 20));

                // Client aléatoire (20% anonyme)
                $clientId = rand(0, 4) !== 0
                    ? $this->clientIds[array_rand($this->clientIds)]
                    : null;

                $nbProduits = rand(1, 4);
                $indices    = (array) array_rand($this->produitIds, min($nbProduits, count($this->produitIds)));

                $sousTotal = 0;
                $lignes    = [];

                foreach ($indices as $idx) {
                    $produit   = $this->produitIds[$idx];
                    $quantite  = rand(1, 10);
                    $prixUnit  = $produit['prix_vente'];

                    $remiseType  = null;
                    $remiseValeur = null;
                    if (rand(0, 5) === 0) {
                        $remiseType  = rand(0, 1) ? 'pourcentage' : 'montant';
                        $remiseValeur = $remiseType === 'pourcentage' ? rand(5, 20) : rand(500, 2000);
                    }

                    $totalLigne = $prixUnit * $quantite;
                    if ($remiseType === 'pourcentage') {
                        $totalLigne -= $totalLigne * $remiseValeur / 100;
                    } elseif ($remiseType === 'montant') {
                        $totalLigne -= $remiseValeur;
                    }
                    $totalLigne = max(0, round($totalLigne, 2));
                    $sousTotal += $totalLigne;

                    $lignes[] = [
                        'produit_id'                  => $produit['id'],
                        'quantite'                    => $quantite,
                        'prix_unitaire'               => $prixUnit,
                        'remise_type'                 => $remiseType,
                        'remise_valeur'               => $remiseValeur,
                        'total_ligne'                 => $totalLigne,
                        'cout_moyen_pondere_snapshot' => $produit['prix_achat'],
                    ];
                }

                // Remise globale (10% des ventes)
                $remiseGlobaleType   = null;
                $remiseGlobaleValeur = null;
                $total               = round($sousTotal, 2);

                if (rand(0, 9) === 0) {
                    $remiseGlobaleType   = 'pourcentage';
                    $remiseGlobaleValeur = rand(5, 15);
                    $total               = round($sousTotal * (1 - $remiseGlobaleValeur / 100), 2);
                }

                $statutPaiement = $this->tirerStatutPaiement($mois);
                $montantPaye    = $this->calculerMontantPaye($total, $statutPaiement);

                $numero = 'VTE-E' . $this->entrepriseId . '-' . $dateVente->format('Ymd') . '-' . str_pad($totalVentes + 1, 5, '0', STR_PAD_LEFT);

                $venteId = DB::table('ventes')->insertGetId([
                    'entreprise_id'         => $this->entrepriseId,
                    'entrepot_id'           => $this->entrepotPrincipalId,
                    'client_id'             => $clientId,
                    'session_caisse_id'     => null,
                    'numero'                => $numero,
                    'type'                  => 'vente',
                    'vente_origine_id'      => null,
                    'statut'               => 'validee',
                    'sous_total'            => round($sousTotal, 2),
                    'remise_globale_type'   => $remiseGlobaleType,
                    'remise_globale_valeur' => $remiseGlobaleValeur,
                    'total'                 => $total,
                    'statut_paiement'       => $statutPaiement,
                    'montant_paye'          => $montantPaye,
                    'user_id'               => $this->adminId,
                    'created_at'            => $dateVente,
                ]);

                foreach ($lignes as $ligne) {
                    DB::table('lignes_vente')->insert(array_merge($ligne, [
                        'vente_id'    => $venteId,
                        'variante_id' => null,
                        'created_at'  => $dateVente,
                    ]));

                    $this->creerMouvementSortie(
                        $ligne['produit_id'],
                        $this->entrepotPrincipalId,
                        $ligne['quantite'],
                        $venteId,
                        $dateVente
                    );
                }

                $this->creerPaiementsVente($venteId, $total, $montantPaye, $statutPaiement, $dateVente);

                $totalVentes++;
            }
        }

        $this->command->info("  ✓ {$totalVentes} ventes créées");
    }

    private function creerPaiementsVente(
        int $venteId,
        float $total,
        float $montantPaye,
        string $statut,
        Carbon $dateVente
    ): void {
        if ($statut === 'impayee' || $montantPaye <= 0) return;

        $modes = ['especes', 'mobile_money', 'carte', 'virement', 'credit'];
        $mode  = $modes[array_rand($modes)];

        if ($statut === 'payee') {
            // 20% de chance d'avoir 2 modes de paiement
            if (rand(0, 4) === 0) {
                $part1 = round($montantPaye * rand(40, 70) / 100, 2);
                $part2 = $montantPaye - $part1;

                DB::table('paiements_vente')->insert([
                    'vente_id'      => $venteId,
                    'mode_paiement' => $modes[array_rand($modes)],
                    'montant'       => $part1,
                    'recu_de'       => null,
                    'rendu'         => null,
                    'user_id'       => $this->adminId,
                    'created_at'    => $dateVente,
                ]);
                DB::table('paiements_vente')->insert([
                    'vente_id'      => $venteId,
                    'mode_paiement' => $modes[array_rand($modes)],
                    'montant'       => $part2,
                    'recu_de'       => null,
                    'rendu'         => null,
                    'user_id'       => $this->adminId,
                    'created_at'    => $dateVente,
                ]);
            } else {
                $recuDe = $mode === 'especes' ? round($total + rand(0, 5000), -2) : null;
                $rendu  = $recuDe ? round($recuDe - $total, 2) : null;

                DB::table('paiements_vente')->insert([
                    'vente_id'      => $venteId,
                    'mode_paiement' => $mode,
                    'montant'       => $montantPaye,
                    'recu_de'       => $recuDe,
                    'rendu'         => $rendu,
                    'user_id'       => $this->adminId,
                    'created_at'    => $dateVente,
                ]);
            }
        } else {
            // partielle
            DB::table('paiements_vente')->insert([
                'vente_id'      => $venteId,
                'mode_paiement' => $mode,
                'montant'       => $montantPaye,
                'recu_de'       => null,
                'rendu'         => null,
                'user_id'       => $this->adminId,
                'created_at'    => $dateVente,
            ]);
        }
    }

    // =========================================================================
    // MOUVEMENTS DE STOCK
    // =========================================================================

    private function creerMouvementEntree(
        int $produitId,
        int $entrepotId,
        int $quantite,
        float $prixAchat,
        int $receptionId,
        Carbon $date
    ): void {
        $stockRow    = DB::table('stocks')
            ->where('produit_id', $produitId)
            ->where('entrepot_id', $entrepotId)
            ->whereNull('variante_id')
            ->first();

        $qteActuelle = $stockRow ? max(0, $stockRow->quantite) : 0;
        $cmpApres    = $qteActuelle > 0
            ? round(($qteActuelle * $prixAchat + $quantite * $prixAchat) / ($qteActuelle + $quantite), 2)
            : $prixAchat;

        $mouvementId = DB::table('mouvements_stock')->insertGetId([
            'entreprise_id'            => $this->entrepriseId,
            'produit_id'               => $produitId,
            'variante_id'              => null,
            'entrepot_id'              => $entrepotId,
            'entrepot_destination_id'  => null,
            'type'                     => 'entree',
            'quantite'                 => $quantite,
            'prix_achat_unitaire'      => $prixAchat,
            'cout_moyen_pondere_apres' => $cmpApres,
            'motif'                    => 'Réception fournisseur',
            'source_type'              => 'reception_fournisseur',
            'source_id'                => $receptionId,
            'user_id'                  => $this->adminId,
            'sens'                     => 'entree',
            'created_at'               => $date,
        ]);

        DB::table('stocks')
            ->where('produit_id', $produitId)
            ->where('entrepot_id', $entrepotId)
            ->whereNull('variante_id')
            ->increment('quantite', $quantite);

        DB::table('stock_lots')->insert([
            'entreprise_id'       => $this->entrepriseId,
            'mouvement_id'        => $mouvementId,
            'produit_id'          => $produitId,
            'variante_id'         => null,
            'entrepot_id'         => $entrepotId,
            'quantite_initiale'   => $quantite,
            'quantite_restante'   => $quantite,
            'prix_achat_unitaire' => $prixAchat,
            'created_at'          => $date,
        ]);
    }

    private function creerMouvementSortie(
        int $produitId,
        int $entrepotId,
        int $quantite,
        int $venteId,
        Carbon $date
    ): void {
        $stockRow = DB::table('stocks')
            ->where('produit_id', $produitId)
            ->where('entrepot_id', $entrepotId)
            ->whereNull('variante_id')
            ->first();

        $qteActuelle = $stockRow ? max(0, $stockRow->quantite) : 0;

        // Ajuster la quantite si le stock est insuffisant
        $quantiteReelle = min($quantite, $qteActuelle);
        if ($quantiteReelle <= 0) return;

        DB::table('mouvements_stock')->insert([
            'entreprise_id'            => $this->entrepriseId,
            'produit_id'               => $produitId,
            'variante_id'              => null,
            'entrepot_id'              => $entrepotId,
            'entrepot_destination_id'  => null,
            'type'                     => 'sortie',
            'quantite'                 => $quantiteReelle,
            'prix_achat_unitaire'      => null,
            'cout_moyen_pondere_apres' => null,
            'motif'                    => 'Vente',
            'source_type'              => 'vente',
            'source_id'                => $venteId,
            'user_id'                  => $this->adminId,
            'sens'                     => 'sortie',
            'created_at'               => $date,
        ]);

        DB::table('stocks')
            ->where('produit_id', $produitId)
            ->where('entrepot_id', $entrepotId)
            ->whereNull('variante_id')
            ->update([
                'quantite'   => DB::raw("GREATEST(0, quantite - {$quantiteReelle})"),
                'updated_at' => now(),
            ]);
    }

    private function creerMouvementsAjustement(): void
    {
        $this->command->info('🔧 Création des mouvements d\'ajustement et transferts...');

        $total = 0;

        // Ajustements pour chaque produit
        foreach ($this->produitIds as $produit) {
            $nbAjustements = rand(3, 6);

            for ($a = 0; $a < $nbAjustements; $a++) {
                $date       = now()->subDays(rand(1, 180))->startOfDay()->addHours(rand(8, 17));
                $entrepotId = rand(0, 2) === 0 ? $this->entrepotSecondaireId : $this->entrepotPrincipalId;
                $sens       = rand(0, 2) === 0 ? 'entree' : 'sortie'; // 33% entrée, 67% sortie
                $quantite   = rand(1, 20);

                $motifs = $sens === 'entree'
                    ? ['Surplus inventaire', 'Retour client', 'Correction manuelle', 'Retour prestataire']
                    : ['Casse / avarie', 'Manquant inventaire', 'Don / Offert', 'Périmé', 'Vol constaté'];

                DB::table('mouvements_stock')->insert([
                    'entreprise_id'            => $this->entrepriseId,
                    'produit_id'               => $produit['id'],
                    'variante_id'              => null,
                    'entrepot_id'              => $entrepotId,
                    'entrepot_destination_id'  => null,
                    'type'                     => 'ajustement',
                    'quantite'                 => $quantite,
                    'prix_achat_unitaire'      => $sens === 'entree' ? $produit['prix_achat'] : null,
                    'cout_moyen_pondere_apres' => null,
                    'motif'                    => $motifs[array_rand($motifs)],
                    'source_type'              => 'manuel',
                    'source_id'                => null,
                    'user_id'                  => $this->adminId,
                    'sens'                     => $sens,
                    'created_at'               => $date,
                ]);

                if ($sens === 'entree') {
                    DB::table('stocks')
                        ->where('produit_id', $produit['id'])
                        ->where('entrepot_id', $entrepotId)
                        ->whereNull('variante_id')
                        ->increment('quantite', $quantite, ['updated_at' => now()]);
                } else {
                    DB::table('stocks')
                        ->where('produit_id', $produit['id'])
                        ->where('entrepot_id', $entrepotId)
                        ->whereNull('variante_id')
                        ->update([
                            'quantite'   => DB::raw("GREATEST(0, quantite - {$quantite})"),
                            'updated_at' => now(),
                        ]);
                }

                $total++;
            }
        }

        // Transferts entre entrepôts (sur les 3 premiers produits)
        foreach (array_slice($this->produitIds, 0, 3) as $produit) {
            for ($t = 0; $t < 4; $t++) {
                $date     = now()->subDays(rand(1, 90))->startOfDay()->addHours(rand(8, 17));
                $quantite = rand(5, 30);

                DB::table('mouvements_stock')->insert([
                    'entreprise_id'            => $this->entrepriseId,
                    'produit_id'               => $produit['id'],
                    'variante_id'              => null,
                    'entrepot_id'              => $this->entrepotPrincipalId,
                    'entrepot_destination_id'  => $this->entrepotSecondaireId,
                    'type'                     => 'transfert',
                    'quantite'                 => $quantite,
                    'prix_achat_unitaire'      => null,
                    'cout_moyen_pondere_apres' => null,
                    'motif'                    => 'Transfert de réapprovisionnement',
                    'source_type'              => 'manuel',
                    'source_id'                => null,
                    'user_id'                  => $this->adminId,
                    'sens'                     => 'sortie',
                    'created_at'               => $date,
                ]);

                DB::table('stocks')
                    ->where('produit_id', $produit['id'])
                    ->where('entrepot_id', $this->entrepotPrincipalId)
                    ->whereNull('variante_id')
                    ->update([
                        'quantite'   => DB::raw("GREATEST(0, quantite - {$quantite})"),
                        'updated_at' => now(),
                    ]);

                DB::table('stocks')
                    ->where('produit_id', $produit['id'])
                    ->where('entrepot_id', $this->entrepotSecondaireId)
                    ->whereNull('variante_id')
                    ->increment('quantite', $quantite, ['updated_at' => now()]);

                $total++;
            }
        }

        $this->command->info("  ✓ {$total} mouvements d'ajustement et transferts créés");
    }

    // =========================================================================
    // HELPERS STATUT PAIEMENT
    // =========================================================================

    /**
     * Distribution des statuts selon l'ancienneté (plus ancien = plus souvent payé).
     *
     * mois >= 4 : 65% payée | 25% partielle | 10% impayée
     * mois 2-3  : 50% payée | 30% partielle | 20% impayée
     * mois 0-1  : 30% payée | 35% partielle | 35% impayée
     */
    private function tirerStatutPaiement(int $mois): string
    {
        $rand = rand(1, 100);

        if ($mois >= 4) {
            if ($rand <= 65) return 'payee';
            if ($rand <= 90) return 'partielle';
            return 'impayee';
        }

        if ($mois >= 2) {
            if ($rand <= 50) return 'payee';
            if ($rand <= 80) return 'partielle';
            return 'impayee';
        }

        // Mois récent (0-1)
        if ($rand <= 30) return 'payee';
        if ($rand <= 65) return 'partielle';
        return 'impayee';
    }

    private function calculerMontantPaye(float $total, string $statut): float
    {
        return match ($statut) {
            'payee'    => $total,
            'partielle'=> round($total * rand(20, 80) / 100, 2),
            default    => 0.0,
        };
    }
}
