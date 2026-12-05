<?php

namespace App\Console\Commands;

use App\Models\Depense;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ClasserJustificatifsParAnnee extends Command
{
    protected $signature = 'justificatifs:classer-par-annee';

    protected $description = 'Range les justificatifs existants dans les dossiers de l’année de leur dépense';

    public function handle(): int
    {
        $disque = Storage::disk('justificatifs');
        $classes = 0;
        $echecs = 0;
        DB::table('documents_justificatifs as j')
            ->join('depenses as d', fn ($jointure) => $jointure
                ->on('d.id', '=', 'j.entite_liee_id')->on('d.entreprise_id', '=', 'j.entreprise_id'))
            ->where('j.entite_liee_type', (new Depense)->getMorphClass())
            ->select('j.id', 'j.entreprise_id', 'j.chemin', 'j.sha256', 'd.date_depense')
            ->chunkById(100, function ($documents) use ($disque, &$classes, &$echecs) {
                foreach ($documents as $document) {
                    $ancienChemin = $document->chemin;
                    if (dirname($ancienChemin) !== (string) $document->entreprise_id) {
                        continue;
                    }

                    $destination = $document->entreprise_id.'/'.substr($document->date_depense, 0, 4).'/'.basename($ancienChemin);
                    try {
                        if (! $disque->exists($ancienChemin) || ! hash_equals($document->sha256, $disque->checksum($ancienChemin, ['checksum_algo' => 'sha256']))) {
                            throw new RuntimeException('Le fichier original est absent ou son empreinte diffère.');
                        }
                        if (! $disque->exists($destination)) {
                            $disque->copy($ancienChemin, $destination);
                        }
                        if (! hash_equals($document->sha256, $disque->checksum($destination, ['checksum_algo' => 'sha256']))) {
                            throw new RuntimeException('L’empreinte du fichier de destination diffère.');
                        }
                        $modifie = DB::table('documents_justificatifs')->where('id', $document->id)
                            ->where('chemin', $ancienChemin)->update(['chemin' => $destination]);
                        if ($modifie) {
                            $disque->delete($ancienChemin);
                            $classes++;
                        }
                    } catch (Throwable $erreur) {
                        $this->error("Justificatif {$document->id}. {$erreur->getMessage()}");
                        $echecs++;
                    }
                }
            }, 'j.id', 'id');

        $this->info("{$classes} justificatif(s) reclassé(s).");

        return $echecs ? self::FAILURE : self::SUCCESS;
    }
}
