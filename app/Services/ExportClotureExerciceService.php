<?php

namespace App\Services;

use App\Models\Entreprise;
use App\Models\ExerciceComptable;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;

class ExportClotureExerciceService
{
    public function __construct(private readonly PresentationEtatsClotureService $presentation) {}

    public function telecharger(ExerciceComptable $exercice, Entreprise $entreprise, string $format, ?array $apercu = null): Response
    {
        $provisoire = $apercu !== null;
        $cloture = $apercu ?? $this->presentation->pourLecture($exercice);
        $sections = $this->sections($cloture, $provisoire);
        $prefixe = $provisoire ? 'Cloture_provisoire' : 'Cloture';
        $fichier = "{$prefixe}_{$exercice->date_debut->toDateString()}_{$exercice->date_fin->toDateString()}";
        $titreDocument = $provisoire ? 'États de clôture provisoires' : 'États de clôture';
        $periode = sprintf('Du %s au %s', $exercice->date_debut->format('d/m/Y'), $exercice->date_fin->format('d/m/Y'));
        $devise = $cloture['devise'];
        $statut = $provisoire ? 'Provisoire — pour relecture' : 'Clôturé le '.$exercice->date_cloture->format('d/m/Y');
        $dates = $cloture['presentation']['comparatif'];
        $comparatif = $dates === null ? null : sprintf(
            'Exercice précédent du %s au %s',
            CarbonImmutable::parse($dates['date_debut'])->format('d/m/Y'),
            CarbonImmutable::parse($dates['date_fin'])->format('d/m/Y'),
        );
        $identifiants = implode(' · ', array_filter([
            $entreprise->ifu ? "IFU {$entreprise->ifu}" : null,
            $entreprise->rccm ? "RCCM {$entreprise->rccm}" : null,
            $entreprise->regime_fiscal,
        ]));

        if ($format === 'pdf') {
            return Pdf::loadView('reports.cloture-exercice-pdf', compact('entreprise', 'sections', 'periode', 'devise', 'titreDocument', 'statut', 'identifiants', 'comparatif'))
                ->setPaper('a4', 'landscape')->download($fichier.'.pdf');
        }

        $classeur = new Spreadsheet;
        foreach ($sections as $index => [$titre, $colonnes, $lignes, $totaux]) {
            $feuille = $index === 0 ? $classeur->getActiveSheet() : $classeur->createSheet();
            $feuille->setTitle($titre);
            $feuille->setCellValueExplicit('A1', $entreprise->nom, DataType::TYPE_STRING);
            $feuille->setCellValueExplicit('A2', $identifiants, DataType::TYPE_STRING);
            $feuille->setCellValueExplicit('A3', "$periode · $statut · Montants en $devise", DataType::TYPE_STRING);
            if ($comparatif !== null) {
                $feuille->setCellValueExplicit('A4', $comparatif, DataType::TYPE_STRING);
            }
            $feuille->fromArray([$colonnes], null, 'A5');
            $derniereColonne = Coordinate::stringFromColumnIndex(count($colonnes));
            foreach ([1, 2, 3, 4] as $entete) {
                $feuille->mergeCells("A{$entete}:{$derniereColonne}{$entete}");
            }
            $feuille->getStyle("A5:{$derniereColonne}5")->getFont()->setBold(true);
            $feuille->freezePane('A6');
            foreach ($lignes as $ligneIndex => $ligne) {
                $numeroLigne = $ligneIndex + 6;
                if ($totaux[$ligneIndex] ?? false) {
                    $feuille->getStyle("A{$numeroLigne}:{$derniereColonne}{$numeroLigne}")->getFont()->setBold(true);
                }
                foreach (array_values($ligne) as $colonneIndex => $valeur) {
                    $cellule = [$colonneIndex + 1, $numeroLigne];
                    if (is_string($valeur)) {
                        $feuille->setCellValueExplicit($cellule, $valeur, DataType::TYPE_STRING);
                    } else {
                        $feuille->setCellValue($cellule, $valeur);
                        $feuille->getStyle($cellule)->getNumberFormat()->setFormatCode('#,##0.00');
                    }
                }
            }
            foreach (range(1, count($colonnes)) as $colonne) {
                $feuille->getColumnDimensionByColumn($colonne)->setAutoSize(true);
            }
        }

        return response()->streamDownload(function () use ($classeur) {
            (new Xlsx($classeur))->save('php://output');
        }, $fichier.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function sections(array $cloture, bool $provisoire): array
    {
        $bilan = $cloture['presentation']['bilan'];
        $resultat = $cloture['presentation']['compte_resultat'];
        $tresorerie = $cloture['tresorerie'];
        $actif = array_map(fn ($ligne) => [
            $ligne['libelle'], $ligne['brut'], $ligne['corrections'], $ligne['montant'], $ligne['precedent'] ?? '—',
        ], $bilan['actif']);
        $passif = array_map(fn ($ligne) => [
            $ligne['libelle'], $ligne['montant'], $ligne['precedent'] ?? '—',
        ], $bilan['passif']);
        $resultatLignes = array_map(fn ($ligne) => [
            $ligne['reference'], $ligne['libelle'], $ligne['montant'], $ligne['precedent'] ?? '—',
        ], $resultat['lignes']);
        $sections = [
            ['Bilan actif', ['Poste', 'Brut N', 'Amortissements et dépréciations N', 'Net N', 'Net N-1'], $actif, array_column($bilan['actif'], 'total')],
            ['Bilan passif', ['Poste', 'Exercice N', 'Exercice N-1'], $passif, array_column($bilan['passif'], 'total')],
            ['Compte de résultat', ['Réf.', 'Rubrique', 'Exercice N', 'Exercice N-1'], $resultatLignes, array_column($resultat['lignes'], 'total')],
        ];
        $tableauFlux = $cloture['presentation']['tableau_flux'] ?? null;
        if ($tableauFlux !== null) {
            $lignes = array_map(fn ($ligne) => [
                $ligne['reference'], $ligne['libelle'], $ligne['montant'], $ligne['precedent'] ?? '—',
            ], $tableauFlux['lignes']);
            $lignes[] = ['', 'Trésorerie nette de la balance à la clôture', $tableauFlux['solde_comptable'], '—'];
            $lignes[] = ['', 'Écart avec la balance', $tableauFlux['ecart'], '—'];
            $sections[] = [
                $tableauFlux['renseigne'] ? 'Tableau des flux de trésorerie' : 'Proposition tableau des flux',
                ['Réf.', 'Rubrique', 'Exercice N', 'Exercice N-1'], $lignes, array_column($tableauFlux['lignes'], 'total'),
            ];
        }
        if ($resultat['comptes_non_affectes'] !== []) {
            $sections[] = ['Comptes à affecter', ['Compte', 'Hors rubriques du résultat', 'Exercice N', 'Exercice N-1'],
                array_map(fn ($ligne) => [
                    $ligne['compte'], $ligne['libelle'], $ligne['montant'], $ligne['precedent'] ?? '—',
                ], $resultat['comptes_non_affectes']), []];
        }

        $alertes = $cloture['proposition_mouvements']['a_verifier'] ?? [];
        if ($provisoire && $alertes !== []) {
            $sections[] = ['Opérations à vérifier', ['Anomalie', 'Nombre', 'Exemples'],
                array_map(fn ($alerte) => [
                    $alerte['libelle'], (string) $alerte['nombre'],
                    implode(', ', array_column($alerte['operations'] ?? [], 'reference'))
                        ?: implode(', ', array_map(fn ($id) => '#'.$id, $alerte['exemples'])),
                ], $alertes), []];
        }
        $tresorerieLignes = [
            ['Solde d’ouverture', $tresorerie['initiale']],
            ['Encaissements enregistrés', $tresorerie['entrees']],
            ['Décaissements enregistrés', $tresorerie['sorties']],
            ['Solde de clôture', $tresorerie['finale']],
            ['Écart de rapprochement', $tresorerie['ecart']],
        ];
        foreach ($tresorerie['operations'] as $flux) {
            $operation = ucfirst(str_replace('_', ' ', $flux['operation']));
            $tresorerieLignes[] = [$operation.($flux['sens'] === 'entree' ? ' (entrée)' : ' (sortie)'), $flux['montant']];
        }

        return [
            ...$sections,
            ['Balance générale', ['Compte', 'Libellé', 'Ouverture débit', 'Ouverture crédit', 'Mouv. débit', 'Mouv. crédit',
                'Ajust. débit', 'Ajust. crédit', 'Virement débit', 'Virement crédit', 'Solde débiteur', 'Solde créditeur'], $cloture['balance'], []],
            ['Trésorerie', ['Libellé', 'Montant'], $tresorerieLignes, []],
        ];
    }
}
