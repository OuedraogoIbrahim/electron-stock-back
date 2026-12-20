<?php

namespace Database\Seeders;

use App\Models\CategorieDepense;
use App\Models\CompteTresorerie;
use App\Models\Entreprise;
use App\Models\Immobilisation;
use App\Services\LicenceService;
use App\Services\NumerotationService;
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
        $this->creerLicence();
        $this->creerAdmin();
        $this->creerCategoriesEtProduits();
        $this->creerClients();
        $this->creerFournisseurs();
        $this->creerReceptions();
        $this->creerVentes();
        $this->creerMouvementsAjustement();
        $this->creerDepenses();
        $this->creerTresorerie();
        $this->creerImmobilisations();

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
                ['Dépenses', '~45 sur 6 mois'],
                ['Immobilisations', 3],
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
            DB::table('depenses')->where('entreprise_id', $eid)->delete();
            DB::table('amortissements')->where('entreprise_id', $eid)->delete();
            DB::table('immobilisations')->where('entreprise_id', $eid)->delete();
            DB::table('soldes_ouverture')->where('entreprise_id', $eid)->delete();
            DB::table('exercices_comptables')->where('entreprise_id', $eid)->delete();
            DB::table('categories_depense')->where('entreprise_id', $eid)->delete();
            DB::table('declarations_tva')->where('entreprise_id', $eid)->delete();
            DB::table('mouvements_tresorerie')->where('entreprise_id', $eid)->delete();
            DB::table('comptes_tresorerie')->where('entreprise_id', $eid)->delete();
            DB::table('compteurs_documents')->where('entreprise_id', $eid)->delete();
            DB::table('sessions_caisse')->where('entreprise_id', $eid)->delete();
            DB::table('clients')->where('entreprise_id', $eid)->delete();
            DB::table('fournisseurs')->where('entreprise_id', $eid)->delete();
            DB::table('produits')->where('entreprise_id', $eid)->delete();
            DB::table('categories_produits')->where('entreprise_id', $eid)->delete();
            DB::table('entrepots')->where('entreprise_id', $eid)->delete();
            DB::table('users')->where('entreprise_id', $eid)->delete();
            DB::table('configurations')->where('entreprise_id', $eid)->delete();
            DB::table('activations_licence')->where('entreprise_id', $eid)->delete();
            DB::table('licences')->where('entreprise_id', $eid)->delete();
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
            'nom'           => 'Boutique Centrale SARL',
            'adresse'       => 'Avenue Kwamé N\'Krumah, Ouagadougou',
            'telephone'     => '+22625000000',
            'email'         => 'contact@boutiquecentrale.bf',
            'ifu'           => '00145892B',
            'rccm'          => 'BF-OUA-01-2024-B12-00418',
            'regime_fiscal' => 'RSI (Régime Simplifié d\'Imposition)',
            'mobile_money'  => '+22670000001',
            'nom_banque'    => 'Coris Bank International',
            'actif'         => true,
            'created_at'    => now(),
            'updated_at'    => now(),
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
            'tva_activee'                         => false,
            'taux_tva_defaut'                     => 18.00,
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

    private function creerLicence(): void
    {
        $entreprise = Entreprise::find($this->entrepriseId);
        if (! $entreprise) {
            return;
        }

        app(LicenceService::class)->definir(
            $entreprise,
            now()->addYear(),
            'standard',
        );

        $this->command->info('  ✓ Licence de démonstration créée (valide 1 an)');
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
    // DÉPENSES & CATÉGORIES SYSCOHADA
    // =========================================================================

    private function creerDepenses(): void
    {
        $this->command->info('💸 Création des catégories SYSCOHADA et dépenses de démonstration...');

        CategorieDepense::creerCategoriesParDefaut($this->entrepriseId);

        $categories = DB::table('categories_depense')
            ->where('entreprise_id', $this->entrepriseId)
            ->pluck('id', 'code_syscohada')
            ->toArray();

        $templatesMensuels = [
            ['code' => '622', 'libelle' => 'Loyer mensuel boutique & entrepôt', 'montant' => 175000, 'mode' => 'virement'],
            ['code' => '661', 'libelle' => 'Salaires et primes équipe',          'montant' => 320000, 'mode' => 'virement'],
            ['code' => '605', 'libelle' => 'Facture SONABEL + Internet Fibre',   'montant' => 48500,  'mode' => 'mobile_money'],
            ['code' => '618', 'libelle' => 'Frais de livraison et carburant',    'montant' => 25000,  'mode' => 'especes'],
            ['code' => '604', 'libelle' => 'Sachets, rouleaux caisse, papeterie','montant' => 14000,  'mode' => 'especes'],
        ];

        $depensesPonctuelles = [
            ['code' => '624', 'libelle' => 'Réparation climatiseur magasin',     'montant' => 35000,  'mode' => 'especes'],
            ['code' => '627', 'libelle' => 'Impression flyers et banderole',     'montant' => 28000,  'mode' => 'mobile_money'],
            ['code' => '631', 'libelle' => 'Frais de tenue de compte Coris',     'montant' => 7500,   'mode' => 'virement'],
            ['code' => '641', 'libelle' => 'Patente et taxe communale',          'montant' => 45000,  'mode' => 'cheque'],
            ['code' => '658', 'libelle' => 'Frais de gardiennage et divers',     'montant' => 30000,  'mode' => 'especes'],
        ];

        $compteur = 0;

        for ($mois = 5; $mois >= 0; $mois--) {
            $baseDate = now()->subMonths($mois);
            $ym       = $baseDate->format('Ym');

            foreach ($templatesMensuels as $idx => $tpl) {
                $catId = $categories[$tpl['code']] ?? reset($categories);
                $jour  = min(28, 2 + $idx * 5);
                $date  = $mois === 0
                    ? min(now(), $baseDate->copy()->day($jour))
                    : $baseDate->copy()->day($jour);

                $compteur++;
                $montant = (float) $tpl['montant'] + ($idx >= 2 ? rand(-3000, 5000) : 0);

                DB::table('depenses')->insert([
                    'entreprise_id'        => $this->entrepriseId,
                    'numero'               => sprintf('DEP-%s-%04d', $ym, $compteur),
                    'date_depense'         => $date->toDateString(),
                    'categorie_depense_id' => $catId,
                    'fournisseur_id'       => null,
                    'libelle'              => $tpl['libelle'] . ' (' . $baseDate->format('m/Y') . ')',
                    'montant_ht'           => $montant,
                    'tva_montant'          => 0,
                    'montant_ttc'          => $montant,
                    'mode_paiement'        => $tpl['mode'],
                    'statut'               => 'payee',
                    'notes'                => 'Charge récurrente de démonstration',
                    'user_id'              => $this->adminId,
                    'created_at'           => $date,
                    'updated_at'           => $date,
                ]);
            }

            // 1 à 2 dépenses ponctuelles par mois
            $nbPonctuelles = rand(1, 2);
            for ($p = 0; $p < $nbPonctuelles; $p++) {
                $tpl   = $depensesPonctuelles[array_rand($depensesPonctuelles)];
                $catId = $categories[$tpl['code']] ?? reset($categories);
                $date  = $mois === 0
                    ? now()->subDays(rand(0, max(1, now()->day - 1)))
                    : $baseDate->copy()->day(rand(5, 25));

                $compteur++;
                $montant = (float) $tpl['montant'] + rand(-2500, 7500);

                DB::table('depenses')->insert([
                    'entreprise_id'        => $this->entrepriseId,
                    'numero'               => sprintf('DEP-%s-%04d', $ym, $compteur),
                    'date_depense'         => $date->toDateString(),
                    'categorie_depense_id' => $catId,
                    'fournisseur_id'       => ! empty($this->fournisseurIds) && rand(0, 1) ? $this->fournisseurIds[array_rand($this->fournisseurIds)] : null,
                    'libelle'              => $tpl['libelle'],
                    'montant_ht'           => $montant,
                    'tva_montant'          => 0,
                    'montant_ttc'          => $montant,
                    'mode_paiement'        => $tpl['mode'],
                    'statut'               => rand(0, 5) === 0 ? 'validee' : 'payee',
                    'notes'                => null,
                    'user_id'              => $this->adminId,
                    'created_at'           => $date,
                    'updated_at'           => $date,
                ]);
            }
        }

        // 1 dépense datée d'aujourd'hui pour les tests temps réel
        $compteur++;
        DB::table('depenses')->insert([
            'entreprise_id'        => $this->entrepriseId,
            'numero'               => sprintf('DEP-%s-%04d', now()->format('Ym'), $compteur),
            'date_depense'         => now()->toDateString(),
            'categorie_depense_id' => $categories['618'] ?? reset($categories),
            'fournisseur_id'       => null,
            'libelle'              => 'Course livraison express client du jour',
            'montant_ht'           => 5000,
            'tva_montant'          => 0,
            'montant_ttc'          => 5000,
            'mode_paiement'        => 'especes',
            'statut'               => 'payee',
            'notes'                => 'Payé depuis la caisse',
            'user_id'              => $this->adminId,
            'created_at'           => now(),
            'updated_at'           => now(),
        ]);

        $this->command->info("  ✓ 10 catégories SYSCOHADA et {$compteur} dépenses créées");
    }

    // =========================================================================
    // TRÉSORERIE & COHÉRENCE LOT B
    // =========================================================================

    private function creerTresorerie(): void
    {
        $this->command->info('🏦 Initialisation des comptes et mouvements de trésorerie...');

        // Aligner total_ht sur total / montant_total pour les données seedées sans TVA
        DB::table('ventes')
            ->where('entreprise_id', $this->entrepriseId)
            ->update(['total_ht' => DB::raw('total'), 'tva_montant' => 0]);

        DB::table('receptions_fournisseur')
            ->where('entreprise_id', $this->entrepriseId)
            ->update(['total_ht' => DB::raw('montant_total'), 'tva_montant' => 0]);

        CompteTresorerie::creerComptesParDefaut($this->entrepriseId);

        $comptes = CompteTresorerie::where('entreprise_id', $this->entrepriseId)->get()->keyBy('type');

        if ($caisse = $comptes->get('caisse')) {
            $caisse->update(['solde_initial' => 500000]);
        }
        if ($banque = $comptes->get('banque')) {
            $banque->update([
                'libelle'       => 'Coris Bank International',
                'numero_compte' => 'BF021-01004-00014589201-45',
                'solde_initial' => 2500000,
            ]);
        }
        if ($mobile = $comptes->get('mobile_money')) {
            $mobile->update([
                'libelle'       => 'Orange Money / Moov Money',
                'numero_compte' => '+22670000001',
                'solde_initial' => 150000,
            ]);
        }

        $resoudreCompteId = function (string $mode) use ($comptes): ?int {
            return match ($mode) {
                'especes'                   => $comptes->get('caisse')?->id,
                'mobile_money'              => $comptes->get('mobile_money')?->id,
                'carte', 'virement', 'cheque' => $comptes->get('banque')?->id,
                default                     => null,
            };
        };

        $batch = [];

        // 1. Encaissements de ventes
        $paiementsVentes = DB::table('paiements_vente as pv')
            ->join('ventes as v', 'v.id', '=', 'pv.vente_id')
            ->where('v.entreprise_id', $this->entrepriseId)
            ->select(['pv.id', 'pv.mode_paiement', 'pv.montant', 'pv.created_at', 'v.numero', 'v.user_id'])
            ->get();

        foreach ($paiementsVentes as $pv) {
            $compteId = $resoudreCompteId($pv->mode_paiement);
            if (! $compteId || (float) $pv->montant <= 0) {
                continue;
            }
            $date = Carbon::parse($pv->created_at ?? now())->toDateString();
            $batch[] = [
                'entreprise_id'        => $this->entrepriseId,
                'compte_tresorerie_id' => $compteId,
                'date_mouvement'       => $date,
                'sens'                 => 'entree',
                'montant'              => $pv->montant,
                'libelle'              => "Encaissement vente {$pv->numero} ({$pv->mode_paiement})",
                'type_operation'       => 'vente',
                'source_type'          => 'paiement_vente',
                'source_id'            => $pv->id,
                'reference'            => $pv->numero,
                'user_id'              => $pv->user_id ?? $this->adminId,
                'created_at'           => $pv->created_at ?? now(),
                'updated_at'           => $pv->created_at ?? now(),
            ];
        }

        // 2. Règlements fournisseurs
        $paiementsFournisseurs = DB::table('paiements_dette_fournisseur as pdf')
            ->join('receptions_fournisseur as rf', 'rf.id', '=', 'pdf.reception_fournisseur_id')
            ->where('rf.entreprise_id', $this->entrepriseId)
            ->select(['pdf.id', 'pdf.mode_paiement', 'pdf.montant', 'pdf.date_paiement', 'rf.reference_facture', 'rf.id as rf_id', 'rf.user_id'])
            ->get();

        foreach ($paiementsFournisseurs as $pf) {
            $compteId = $resoudreCompteId($pf->mode_paiement);
            if (! $compteId || (float) $pf->montant <= 0) {
                continue;
            }
            $ref = $pf->reference_facture ?: "#{$pf->rf_id}";
            $batch[] = [
                'entreprise_id'        => $this->entrepriseId,
                'compte_tresorerie_id' => $compteId,
                'date_mouvement'       => $pf->date_paiement ?? now()->toDateString(),
                'sens'                 => 'sortie',
                'montant'              => $pf->montant,
                'libelle'              => "Règlement fournisseur {$ref} ({$pf->mode_paiement})",
                'type_operation'       => 'achat',
                'source_type'          => 'paiement_fournisseur',
                'source_id'            => $pf->id,
                'reference'            => $pf->reference_facture,
                'user_id'              => $pf->user_id ?? $this->adminId,
                'created_at'           => now(),
                'updated_at'           => now(),
            ];
        }

        // 3. Dépenses payées / validées hors crédit
        $depenses = DB::table('depenses')
            ->where('entreprise_id', $this->entrepriseId)
            ->whereIn('statut', ['validee', 'payee'])
            ->where('mode_paiement', '!=', 'credit')
            ->get();

        foreach ($depenses as $dep) {
            $compteId = $resoudreCompteId($dep->mode_paiement);
            if (! $compteId || (float) $dep->montant_ttc <= 0) {
                continue;
            }
            $batch[] = [
                'entreprise_id'        => $this->entrepriseId,
                'compte_tresorerie_id' => $compteId,
                'date_mouvement'       => $dep->date_depense,
                'sens'                 => 'sortie',
                'montant'              => $dep->montant_ttc,
                'libelle'              => "Dépense {$dep->numero} — {$dep->libelle}",
                'type_operation'       => 'depense',
                'source_type'          => 'depense',
                'source_id'            => $dep->id,
                'reference'            => $dep->numero,
                'user_id'              => $dep->user_id ?? $this->adminId,
                'created_at'           => $dep->created_at ?? now(),
                'updated_at'           => $dep->updated_at ?? now(),
            ];
        }

        foreach (array_chunk($batch, 200) as $chunk) {
            DB::table('mouvements_tresorerie')->insert($chunk);
        }

        $totalMvts = count($batch);
        $this->command->info("  ✓ 3 comptes de trésorerie et {$totalMvts} mouvements générés");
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
    private function creerImmobilisations(): void
    {
        $numerotation = app(NumerotationService::class);
        $biens = [
            ['Rayonnages de la boutique', '244', 350000, 0, 60, 14],
            ['Ordinateur de caisse', '244', 525000, 25000, 36, 9],
            ['Véhicule utilitaire', '245', 6850000, 850000, 60, 5],
        ];

        DB::transaction(function () use ($biens, $numerotation) {
            foreach ($biens as [$libelle, $compte, $cout, $residuelle, $duree, $mois]) {
                $acquisition = now()->subMonthsNoOverflow($mois)->toDateString();
                Immobilisation::create([
                    'entreprise_id' => $this->entrepriseId,
                    'user_id' => $this->adminId,
                    'numero' => $numerotation->suivant($this->entrepriseId, 'immobilisation'),
                    'libelle' => $libelle,
                    'compte_syscohada' => $compte,
                    'date_acquisition' => $acquisition,
                    'date_mise_en_service' => $acquisition,
                    'valeur_acquisition' => $cout,
                    'valeur_residuelle' => $residuelle,
                    'duree_mois' => $duree,
                ]);
            }
        });
    }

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
