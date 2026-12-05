<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\Exception;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use ZipArchive;

class ImportBalanceMouvementsService
{
    private const MONTANT_MAX = 9_999_999_999_999;

    private const COLONNES = [
        'compte' => ['compte', 'numerodecompte', 'comptesyscohada'],
        'libelle' => ['libelle', 'intitule'],
        'debit' => ['debit', 'debitperiode', 'totaldebit'],
        'credit' => ['credit', 'creditperiode', 'totalcredit'],
    ];

    public function importer(UploadedFile $fichier): array
    {
        $chemin = $fichier->getPathname();
        $extension = strtolower($fichier->getClientOriginalExtension());
        $lecteur = match ($extension) {
            'csv' => (new Csv)->setInputEncoding(Csv::GUESS_ENCODING),
            'xlsx' => new Xlsx,
            default => throw $this->erreur('Choisissez un fichier Excel .xlsx ou CSV.'),
        };
        if ($extension === 'xlsx') {
            $this->verifierArchive($chemin);
        }
        try {
            if (! $lecteur->canRead($chemin)) {
                throw $this->erreur('Le fichier sélectionné ne peut pas être lu.');
            }
            $info = $lecteur->listWorksheetInfo($chemin)[0] ?? null;
            if ($info === null || $info['totalRows'] > 2001 || $info['totalColumns'] > 32) {
                throw $this->erreur('La première feuille doit contenir au plus 2 000 lignes de mouvements et 32 colonnes.');
            }
            $classeur = $lecteur->setReadDataOnly(true)->setLoadSheetsOnly($info['worksheetName'])->load($chemin);
        } catch (Exception) {
            throw $this->erreur('Le fichier sélectionné ne peut pas être lu.');
        }

        try {
            $feuille = $classeur->getSheet(0);
            $entetes = array_map(fn ($valeur) => $this->normaliserEntete((string) $valeur), $feuille->rangeToArray('A1:AF1', null, false)[0]);
            $indices = [];
            foreach (self::COLONNES as $champ => $alias) {
                $positions = array_keys(array_intersect($entetes, $alias));
                if (count($positions) !== 1) {
                    throw $this->erreur('La première ligne doit contenir une colonne Compte, Libellé, Débit et Crédit.');
                }
                $indices[$champ] = $positions[0] + 1;
            }

            $comptes = [];
            for ($numero = 2; $numero <= $feuille->getHighestDataRow(); $numero++) {
                $ligne = [];
                foreach ($indices as $champ => $colonne) {
                    $cellule = $feuille->getCell([$colonne, $numero]);
                    if ($cellule->getDataType() === DataType::TYPE_FORMULA) {
                        throw $this->erreur("Ligne $numero. Importez les valeurs calculées à la place des formules.");
                    }
                    $ligne[$champ] = trim((string) $cellule->getValue());
                }
                if ($ligne === array_fill_keys(array_keys($indices), '')) {
                    continue;
                }
                $code = $ligne['compte'];
                $libelle = $ligne['libelle'];
                if (! preg_match('/^[1-8][0-9]{2,7}$/D', $code) || $libelle === '' || mb_strlen($libelle) > 255) {
                    throw $this->erreur("Ligne $numero. Vérifiez le numéro et le libellé du compte.");
                }

                $comptes[$code] ??= ['libelle' => $libelle, 'debit' => 0, 'credit' => 0];
                foreach (['debit', 'credit'] as $champ) {
                    $comptes[$code][$champ] += $this->centimes($ligne[$champ], $numero);
                    if ($comptes[$code][$champ] > self::MONTANT_MAX) {
                        throw $this->erreur("Le total du compte $code dépasse le montant autorisé.");
                    }
                }
            }
        } finally {
            $classeur->disconnectWorksheets();
        }

        if (count($comptes) < 1 || count($comptes) > 500) {
            throw $this->erreur('Le fichier doit contenir entre 1 et 500 comptes distincts.');
        }
        if (array_sum(array_column($comptes, 'debit')) !== array_sum(array_column($comptes, 'credit'))) {
            throw $this->erreur('Les totaux débit et crédit du fichier doivent être égaux.');
        }
        ksort($comptes, SORT_STRING);
        $mouvements = [];
        foreach ($comptes as $code => $compte) {
            $mouvements[] = [
                'compte_syscohada' => (string) $code,
                'libelle' => $compte['libelle'],
                'debit' => number_format($compte['debit'] / 100, 2, '.', ''),
                'credit' => number_format($compte['credit'] / 100, 2, '.', ''),
            ];
        }

        return $mouvements;
    }

    private function verifierArchive(string $chemin): void
    {
        $archive = new ZipArchive;
        if ($archive->open($chemin) !== true) {
            throw $this->erreur('Le fichier Excel ne peut pas être lu.');
        }
        try {
            $taille = 0;
            for ($i = 0; $i < $archive->numFiles; $i++) {
                $taille += $archive->statIndex($i)['size'];
                if ($taille > 8 * 1024 * 1024 || $i >= 200) {
                    throw $this->erreur('Le fichier Excel contient trop de données pour cet import.');
                }
            }
        } finally {
            $archive->close();
        }
    }

    private function normaliserEntete(string $entete): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii($entete)));
    }

    private function centimes(string $valeur, int $ligne): int
    {
        $nombre = str_replace(',', '.', preg_replace('/[\p{Zs}\t]/u', '', $valeur));
        if ($nombre === '') {
            return 0;
        }
        if (! preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', $nombre) || (float) $nombre > self::MONTANT_MAX / 100) {
            throw $this->erreur("Ligne $ligne. Saisissez des montants positifs avec au plus deux décimales.");
        }

        return (int) round((float) $nombre * 100);
    }

    private function erreur(string $message): ValidationException
    {
        return ValidationException::withMessages(['fichier' => $message]);
    }
}
