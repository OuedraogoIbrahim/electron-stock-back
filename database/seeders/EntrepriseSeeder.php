<?php

namespace Database\Seeders;

use App\Models\CategorieDepense;
use App\Models\CompteTresorerie;
use App\Models\Entreprise;
use App\Models\Configuration;
use App\Models\Entrepot;
use Illuminate\Database\Seeder;

class EntrepriseSeeder extends Seeder
{
    public function run(): void
    {
        $entreprise = Entreprise::updateOrCreate(
            ['email' => 'contact@entreprisetest.com'],
            [
                'nom'           => 'Entreprise Test',
                'adresse'       => 'Ouagadougou, Burkina Faso',
                'telephone'     => '+22670000000',
                'ifu'           => '00099988A',
                'rccm'          => 'BF-OUA-2026-B-0001',
                'regime_fiscal' => 'CME',
                'actif'         => true,
            ]
        );

        Configuration::updateOrCreate(
            ['entreprise_id' => $entreprise->id],
            [
                'mode_authentification_hors_ligne' => 'souple',
                'duree_tolerance_token_expire_heures' => 24,
                'devise_defaut' => 'XOF',
                'format_date' => 'DD/MM/YYYY',
                'seuil_alerte_stock_defaut' => 10,
                'methode_valorisation_stock' => 'CMP',
            ]
        );

        Entrepot::updateOrCreate(
            ['entreprise_id' => $entreprise->id, 'est_principal' => true],
            [
                'nom' => 'Entrepôt principal',
                'adresse' => 'Ouagadougou, Burkina Faso',
                'actif' => true,
            ]
        );

        CategorieDepense::creerCategoriesParDefaut($entreprise->id);
        CompteTresorerie::creerComptesParDefaut($entreprise->id);
    }
}