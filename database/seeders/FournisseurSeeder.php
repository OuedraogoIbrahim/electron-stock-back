<?php

namespace Database\Seeders;

use App\Models\Entreprise;
use App\Models\Fournisseur;
use Illuminate\Database\Seeder;

class FournisseurSeeder extends Seeder
{
    public function run(): void
    {
        $entreprise = Entreprise::where('email', 'contact@entreprisetest.com')->first();

        if (!$entreprise) {
            $this->command->warn('FournisseurSeeder : entreprise test introuvable, skip.');
            return;
        }

        $fournisseurs = [
            [
                'nom' => 'Grossiste Sawadogo',
                'telephone' => '0701020304',
                'email' => 'contact@sawadogo-grossiste.bf',
                'adresse' => 'Ouagadougou, Quartier Patte d\'Oie',
                'actif' => true,
            ],
            [
                'nom' => 'Suppliedma International',
                'telephone' => '0506070809',
                'email' => 'commercial@suppliedma.bf',
                'adresse' => 'Bobo-Dioulasso, Zone Industrielle',
                'actif' => true,
            ],
            [
                'nom' => 'Distributeur CEDEAO',
                'telephone' => '0656565758',
                'email' => null,
                'adresse' => 'Ouagadougou, Marché Central',
                'actif' => true,
            ],
            [
                'nom' => 'Agro-Alimentaire SA',
                'telephone' => '0202020202',
                'email' => 'service@agroalimentaire.bf',
                'adresse' => 'Koudougou, Boulevard de l\'Industrie',
                'actif' => true,
            ],
        ];

        foreach ($fournisseurs as $fournisseur) {
            Fournisseur::updateOrCreate(
                ['nom' => $fournisseur['nom']],
                [
                    'entreprise_id' => $entreprise->id,
                    'telephone' => $fournisseur['telephone'],
                    'email' => $fournisseur['email'],
                    'adresse' => $fournisseur['adresse'],
                    'actif' => $fournisseur['actif'],
                ]
            );
        }
    }
}
