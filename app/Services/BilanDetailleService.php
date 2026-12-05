<?php

namespace App\Services;

class BilanDetailleService
{
    private const ACTIF = [
        'Actif immobilisé' => [
            '21' => 'Immobilisations incorporelles',
            '22' => 'Terrains',
            '23' => 'Bâtiments, installations techniques et agencements',
            '24' => 'Matériel, mobilier et actifs biologiques',
            '25' => 'Avances et acomptes sur immobilisations',
            '26' => 'Titres de participation',
            '27' => 'Autres immobilisations financières',
            '2' => 'Autres postes d’actif immobilisé',
        ],
        'Actif circulant' => [
            '31' => 'Marchandises',
            '32' => 'Matières premières et fournitures liées',
            '33' => 'Autres approvisionnements',
            '34' => 'Produits en cours',
            '35' => 'Services en cours',
            '36' => 'Produits finis',
            '37' => 'Produits intermédiaires et résiduels',
            '38' => 'Stocks en cours de route, en consignation ou en dépôt',
            '3' => 'Autres postes de stocks',
            '40' => 'Avances et autres créances fournisseurs',
            '41' => 'Clients',
            '48' => 'Créances hors activités ordinaires',
            '4' => 'Autres créances',
        ],
        'Trésorerie actif' => [
            '50' => 'Titres de placement',
            '51' => 'Valeurs à encaisser',
            '52' => 'Banques, établissements financiers et assimilés',
            '57' => 'Caisse',
            '5' => 'Autres postes de trésorerie actif',
        ],
        'Écarts de conversion actif' => ['478' => 'Écarts de conversion actif'],
    ];

    private const PASSIF = [
        'Capitaux propres et ressources assimilées' => [
            '10' => 'Capital et postes assimilés',
            '11' => 'Réserves',
            '12' => 'Report à nouveau',
            '13' => 'Résultat net de l’exercice',
            '14' => 'Subventions d’investissement',
            '15' => 'Provisions réglementées et fonds assimilés',
        ],
        'Dettes financières et ressources assimilées' => [
            '16' => 'Emprunts et dettes assimilées',
            '17' => 'Dettes de location-acquisition',
            '18' => 'Dettes liées à des participations et comptes de liaison',
            '19' => 'Provisions financières pour risques et charges',
        ],
        'Passif circulant' => [
            '40' => 'Fournisseurs',
            '41' => 'Avances et autres dettes envers les clients',
            '43' => 'Dettes sociales et envers le personnel',
            '44' => 'Dettes fiscales',
            '48' => 'Dettes hors activités ordinaires',
            '4' => 'Autres dettes',
            '499' => 'Provisions pour risques à court terme',
        ],
        'Trésorerie passif' => [
            '5' => 'Crédits et autres dettes de trésorerie',
            '599' => 'Provisions à court terme à caractère financier',
        ],
        'Écarts de conversion passif' => ['479' => 'Écarts de conversion passif'],
    ];

    public function calculer(array $balance, ?array $balancePrecedente): array
    {
        [$actif, $passif] = $this->ventiler($balance);
        [$actifPrecedent, $passifPrecedent] = $balancePrecedente === null ? [null, null] : $this->ventiler($balancePrecedente);

        return [
            'actif' => $this->presenter(self::ACTIF, $actif, $actifPrecedent, 'Total actif'),
            'passif' => $this->presenter(self::PASSIF, $passif, $passifPrecedent, 'Total passif'),
        ];
    }

    private function ventiler(array $balance): array
    {
        $actif = $passif = [];
        foreach ($balance as $ligne) {
            $code = $ligne['compte'];
            $solde = (int) round($ligne['solde_debit'] * 100) - (int) round($ligne['solde_credit'] * 100);
            if ($solde === 0 || $code[0] > '5') {
                continue;
            }

            [$cote, $rubrique, $correction] = $this->affecter($code, $solde);
            if ($cote === 'passif') {
                $passif[$rubrique]['brut'] = ($passif[$rubrique]['brut'] ?? 0) - $solde;
            } elseif ($correction) {
                $actif[$rubrique]['corrections'] = ($actif[$rubrique]['corrections'] ?? 0) - $solde;
            } else {
                $actif[$rubrique]['brut'] = ($actif[$rubrique]['brut'] ?? 0) + $solde;
            }
        }

        return [$actif, $passif];
    }

    private function affecter(string $code, int $solde): array
    {
        $classe = $code[0];
        $prefixe = substr($code, 0, 2);
        $compte = substr($code, 0, 3);

        return match (true) {
            $classe === '1' => ['passif', $prefixe, false],
            $prefixe === '28' || $prefixe === '29' => ['actif', str_contains('1234567', $code[2]) ? '2'.$code[2] : '2', true],
            $classe === '2' => ['actif', str_contains('1234567', $code[1]) ? $prefixe : '2', false],
            $prefixe === '39' => ['actif', str_contains('12345678', $code[2]) ? '3'.$code[2] : '3', true],
            $classe === '3' => ['actif', str_contains('12345678', $code[1]) ? $prefixe : '3', false],
            $compte === '478' => ['actif', '478', false],
            $compte === '479' || $compte === '499' || $compte === '599' => ['passif', $compte, false],
            $prefixe === '49' => ['actif', $this->creance('4'.$code[2]), true],
            $classe === '4' && $solde > 0 => ['actif', $this->creance($prefixe), false],
            $classe === '4' => ['passif', match ($prefixe) {
                '40', '41', '44', '48' => $prefixe,
                '42', '43' => '43',
                default => '4',
            }, false],
            $prefixe === '59' => ['actif', $this->disponibilite('5'.$code[2]), true],
            $solde > 0 => ['actif', $this->disponibilite($prefixe), false],
            default => ['passif', '5', false],
        };
    }

    private function creance(string $prefixe): string
    {
        return in_array($prefixe, ['40', '41', '48'], true) ? $prefixe : '4';
    }

    private function disponibilite(string $prefixe): string
    {
        return match ($prefixe) {
            '50', '51', '57' => $prefixe,
            '52', '53', '55' => '52',
            default => '5',
        };
    }

    private function presenter(array $rubriques, array $montants, ?array $precedents, string $libelleTotal): array
    {
        $lignes = [];
        $totalBrut = $totalCorrections = $totalPrecedent = 0;
        foreach ($rubriques as $groupe => $postes) {
            $brutGroupe = $correctionsGroupe = $precedentGroupe = 0;
            foreach ($postes as $code => $libelle) {
                $brut = $montants[$code]['brut'] ?? 0;
                $corrections = $montants[$code]['corrections'] ?? 0;
                $precedent = ($precedents[$code]['brut'] ?? 0) - ($precedents[$code]['corrections'] ?? 0);
                $lignes[] = $this->ligne($libelle, $brut, $corrections, $precedents === null ? null : $precedent);
                $brutGroupe += $brut;
                $correctionsGroupe += $corrections;
                $precedentGroupe += $precedent;
            }
            if (count($postes) > 1) {
                $lignes[] = $this->ligne('Total '.$groupe, $brutGroupe, $correctionsGroupe, $precedents === null ? null : $precedentGroupe, true);
            }
            $totalBrut += $brutGroupe;
            $totalCorrections += $correctionsGroupe;
            $totalPrecedent += $precedentGroupe;
        }
        $lignes[] = $this->ligne($libelleTotal, $totalBrut, $totalCorrections, $precedents === null ? null : $totalPrecedent, true);

        return $lignes;
    }

    private function ligne(string $libelle, int $brut, int $corrections, ?int $precedent, bool $total = false): array
    {
        return [
            'libelle' => $libelle,
            'brut' => $brut / 100,
            'corrections' => $corrections / 100,
            'montant' => ($brut - $corrections) / 100,
            'precedent' => $precedent === null ? null : $precedent / 100,
            'total' => $total,
        ];
    }
}
