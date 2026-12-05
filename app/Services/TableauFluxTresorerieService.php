<?php

namespace App\Services;

class TableauFluxTresorerieService
{
    public const RUBRIQUES_SAISISSABLES = [
        'FA', 'FB', 'FC', 'FD', 'FE', 'FF', 'FG', 'FH', 'FI', 'FJ', 'FK', 'FL', 'FM', 'FN', 'FO', 'FP', 'FQ',
    ];

    private const LIBELLES = [
        'ZA' => 'Trésorerie nette à l’ouverture',
        'FA' => 'Capacité d’autofinancement globale',
        'FB' => 'Variation de l’actif circulant hors activités ordinaires',
        'FC' => 'Variation des stocks',
        'FD' => 'Variation des créances',
        'FE' => 'Variation du passif circulant',
        'ZF' => 'Flux des activités opérationnelles',
        'FF' => 'Acquisitions d’immobilisations incorporelles',
        'FG' => 'Acquisitions d’immobilisations corporelles',
        'FH' => 'Acquisitions d’immobilisations financières',
        'FI' => 'Cessions d’immobilisations incorporelles et corporelles',
        'FJ' => 'Cessions d’immobilisations financières',
        'ZG' => 'Flux des activités d’investissement',
        'FK' => 'Augmentations de capital par apports nouveaux',
        'FL' => 'Subventions d’investissement reçues',
        'FM' => 'Prélèvements sur le capital',
        'FN' => 'Dividendes versés',
        'ZH' => 'Flux provenant des capitaux propres',
        'FO' => 'Emprunts',
        'FP' => 'Autres dettes financières',
        'FQ' => 'Remboursements des emprunts et autres dettes financières',
        'ZI' => 'Flux provenant des capitaux étrangers',
        'ZJ' => 'Flux des activités de financement',
        'ZK' => 'Variation de la trésorerie nette',
        'ZL' => 'Trésorerie nette à la clôture',
    ];

    public function calculer(array $cloture, ?array $saisie, ?array $precedent): array
    {
        [$propositions, $ouverture, $clotureComptable] = $this->proposer($cloture);
        $montants = $propositions;
        foreach ($saisie ?? [] as $ref => $montant) {
            $montants[$ref] = self::centimes($montant);
        }
        $montants['ZA'] = $ouverture;
        $montants['ZF'] = $montants['FA'] + $montants['FB'] + $montants['FC'] + $montants['FD'] + $montants['FE'];
        $montants['ZG'] = $montants['FF'] + $montants['FG'] + $montants['FH'] + $montants['FI'] + $montants['FJ'];
        $montants['ZH'] = $montants['FK'] + $montants['FL'] + $montants['FM'] + $montants['FN'];
        $montants['ZI'] = $montants['FO'] + $montants['FP'] + $montants['FQ'];
        $montants['ZJ'] = $montants['ZH'] + $montants['ZI'];
        $montants['ZK'] = $montants['ZF'] + $montants['ZG'] + $montants['ZJ'];
        $montants['ZL'] = $ouverture + $montants['ZK'];
        $referencePrecedente = array_column($precedent['lignes'] ?? [], 'montant', 'reference');
        $lignes = [];
        foreach (self::LIBELLES as $ref => $libelle) {
            $lignes[] = [
                'reference' => $ref,
                'libelle' => $libelle,
                'montant' => $montants[$ref] / 100,
                'precedent' => $referencePrecedente[$ref] ?? null,
                'total' => $ref[0] === 'Z',
            ];
        }

        return [
            'renseigne' => $saisie !== null,
            'lignes' => $lignes,
            'propositions' => array_map(fn (int $montant) => $montant / 100, $propositions),
            'solde_comptable' => $clotureComptable / 100,
            'ecart' => ($clotureComptable - $montants['ZL']) / 100,
        ];
    }

    private function proposer(array $cloture): array
    {
        $propositions = array_fill_keys(self::RUBRIQUES_SAISISSABLES, 0);
        $propositions['FA'] = self::centimes($cloture['resultat_net']);
        foreach ($cloture['resultat'] as $ligne) {
            // Retirer du résultat les charges et produits calculés et les cessions d’immobilisations.
            if (preg_match('/^(68|69|79|81|82|85|86)/', $ligne['compte'])) {
                $propositions['FA'] -= self::centimes($ligne['montant']);
            }
        }

        $ouverture = $fin = 0;
        foreach ($cloture['balance'] as $ligne) {
            $code = $ligne['compte'];
            $debutCompte = self::centimes($ligne['ouverture_debit']) - self::centimes($ligne['ouverture_credit']);
            $finCompte = self::centimes($ligne['solde_debit']) - self::centimes($ligne['solde_credit']);
            if ($code[0] === '5') {
                $ouverture += $debutCompte;
                $fin += $finCompte;
            } elseif ($code[0] === '3' && ! str_starts_with($code, '39')) {
                $propositions['FC'] += $debutCompte - $finCompte;
            } elseif ($code[0] === '4' && ! preg_match('/^(404|478|479|481|49)/', $code)) {
                $ref = str_starts_with($code, '48') ? 'FB' : 'FD';
                $propositions[$ref] += max($debutCompte, 0) - max($finCompte, 0);
                $propositions['FE'] += max(-$finCompte, 0) - max(-$debutCompte, 0);
            }
        }
        foreach ($cloture['tresorerie']['operations'] as $operation) {
            $ref = match ($operation['operation']) {
                'apport_capital' => $operation['sens'] === 'entree' ? 'FK' : 'FM',
                'emprunt' => $operation['sens'] === 'entree' ? 'FO' : null,
                'remboursement_emprunt' => $operation['sens'] === 'sortie' ? 'FQ' : null,
                default => null,
            };
            if ($ref !== null) {
                $propositions[$ref] += self::centimes($operation['montant']) * ($operation['sens'] === 'entree' ? 1 : -1);
            }
        }

        return [$propositions, $ouverture, $fin];
    }

    private static function centimes(string|int|float $montant): int
    {
        return (int) round((float) $montant * 100);
    }
}
