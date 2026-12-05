<?php

namespace App\Services;

class CompteResultatSyscohadaService
{
    // Les lignes X sont des sous-totaux, calculés à partir des références précédentes.
    private const RUBRIQUES = [
        'TA' => ['Ventes de marchandises', ['701']],
        'RA' => ['Achats de marchandises', ['601']],
        'RB' => ['Variation des stocks de marchandises', ['6031']],
        'XA' => ['Marge commerciale', ['TA', 'RA', 'RB']],
        'TB' => ['Ventes de produits fabriqués', ['702', '703', '704']],
        'TC' => ['Travaux et services vendus', ['705', '706']],
        'TD' => ['Produits accessoires', ['707']],
        'XB' => ['Chiffre d’affaires', ['TA', 'TB', 'TC', 'TD']],
        'TE' => ['Production stockée ou déstockage', ['73']],
        'TF' => ['Production immobilisée', ['72']],
        'TG' => ['Subventions d’exploitation', ['71']],
        'TH' => ['Autres produits', ['75']],
        'TI' => ['Transferts de charges d’exploitation', ['781']],
        'RC' => ['Achats de matières premières et fournitures liées', ['602']],
        'RD' => ['Variation des stocks de matières premières et fournitures liées', ['6032']],
        'RE' => ['Autres achats', ['604', '605', '608']],
        'RF' => ['Variation des stocks d’autres approvisionnements', ['6033']],
        'RG' => ['Transports', ['61']],
        'RH' => ['Services extérieurs', ['62', '63']],
        'RI' => ['Impôts et taxes', ['64']],
        'RJ' => ['Autres charges', ['65']],
        'XC' => ['Valeur ajoutée', ['XB', 'RA', 'RB', 'TE', 'TF', 'TG', 'TH', 'TI', 'RC', 'RD', 'RE', 'RF', 'RG', 'RH', 'RI', 'RJ']],
        'RK' => ['Charges de personnel', ['66']],
        'XD' => ['Excédent brut d’exploitation', ['XC', 'RK']],
        'TJ' => ['Reprises d’amortissements, de provisions et de dépréciations', ['791', '798']],
        'RL' => ['Dotations aux amortissements, aux provisions et aux dépréciations', ['681', '691']],
        'XE' => ['Résultat d’exploitation', ['XD', 'TJ', 'RL']],
        'TK' => ['Revenus financiers et assimilés', ['77']],
        'TL' => ['Reprises de provisions et de dépréciations financières', ['797']],
        'TM' => ['Transferts de charges financières', ['787']],
        'RM' => ['Frais financiers et charges assimilées', ['67']],
        'RN' => ['Dotations aux provisions et aux dépréciations financières', ['697']],
        'XF' => ['Résultat financier', ['TK', 'TL', 'TM', 'RM', 'RN']],
        'XG' => ['Résultat des activités ordinaires', ['XE', 'XF']],
        'TN' => ['Produits des cessions d’immobilisations', ['82']],
        'TO' => ['Autres produits hors activités ordinaires', ['84', '86', '88']],
        'RO' => ['Valeurs comptables des cessions d’immobilisations', ['81']],
        'RP' => ['Autres charges hors activités ordinaires', ['83', '85']],
        'XH' => ['Résultat hors activités ordinaires', ['TN', 'TO', 'RO', 'RP']],
        'RQ' => ['Participation des travailleurs', ['87']],
        'RS' => ['Impôts sur le résultat', ['89']],
        'XI' => ['Résultat net des rubriques ci-dessus', ['XG', 'XH', 'RQ', 'RS']],
    ];

    public function calculer(array $resultat, ?array $resultatPrecedent): array
    {
        [$montants, $horsRubriques] = $this->ventiler($resultat);
        [$precedents, $horsRubriquesPrecedents] = $resultatPrecedent === null
            ? [null, []]
            : $this->ventiler($resultatPrecedent);
        $lignes = [];
        foreach (self::RUBRIQUES as $ref => [$libelle]) {
            $lignes[] = [
                'reference' => $ref,
                'libelle' => $libelle,
                'montant' => $montants[$ref] / 100,
                'precedent' => $precedents === null ? null : $precedents[$ref] / 100,
                'total' => $ref[0] === 'X',
            ];
        }

        $comptes = array_keys($horsRubriques + $horsRubriquesPrecedents);
        sort($comptes, SORT_STRING);
        $nonAffectes = [];
        foreach ($comptes as $code) {
            $nonAffectes[] = [
                'compte' => (string) $code,
                'libelle' => $horsRubriques[$code]['libelle'] ?? $horsRubriquesPrecedents[$code]['libelle'],
                'montant' => ($horsRubriques[$code]['montant'] ?? 0) / 100,
                'precedent' => $precedents === null ? null : ($horsRubriquesPrecedents[$code]['montant'] ?? 0) / 100,
            ];
        }

        return [
            'lignes' => $lignes,
            'comptes_non_affectes' => $nonAffectes,
        ];
    }

    private function ventiler(array $resultat): array
    {
        $montants = array_fill_keys(array_keys(self::RUBRIQUES), 0);
        $nonAffectes = [];
        foreach ($resultat as $ligne) {
            $montant = (int) round($ligne['montant'] * 100);
            $reference = $this->referenceCompte($ligne['compte']);
            if ($reference === null) {
                $nonAffectes[$ligne['compte']] = ['libelle' => $ligne['libelle'], 'montant' => $montant];
            } else {
                $montants[$reference] += $montant;
            }
        }
        foreach (self::RUBRIQUES as $ref => [, $composition]) {
            if ($ref[0] === 'X') {
                $montants[$ref] = array_sum(array_intersect_key($montants, array_flip($composition)));
            }
        }

        return [$montants, $nonAffectes];
    }

    private function referenceCompte(string $code): ?string
    {
        foreach (self::RUBRIQUES as $ref => [, $prefixes]) {
            if ($ref[0] === 'X') {
                continue;
            }
            foreach ($prefixes as $prefixe) {
                if (str_starts_with($code, $prefixe)) {
                    return $ref;
                }
            }
        }

        return null;
    }
}
