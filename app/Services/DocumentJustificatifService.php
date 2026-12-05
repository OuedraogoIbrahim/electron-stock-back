<?php

namespace App\Services;

use App\Models\Depense;
use App\Models\DocumentJustificatif;
use App\Models\ReceptionFournisseur;
use App\Models\RetourFournisseur;
use App\Traits\Auditable;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class DocumentJustificatifService
{
    use Auditable;

    private const EXTENSIONS = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public function deposer(Depense|ReceptionFournisseur|RetourFournisseur $entite, int $userId, UploadedFile $fichier, ?string $idDepot = null): DocumentJustificatif
    {
        $mime = $fichier->getMimeType();
        $extension = self::EXTENSIONS[$mime] ?? null;
        if ($extension === null) {
            throw ValidationException::withMessages(['fichier' => 'Sélectionnez un justificatif PDF, JPEG ou PNG.']);
        }

        $empreinte = hash_file('sha256', $fichier->getPathname());
        abort_if($empreinte === false, 422, 'Impossible de lire le fichier envoyé.');
        $nom = preg_replace('~[\x00-\x1f\x7f%]~', '', $fichier->getClientOriginalName());
        $nom = basename(str_replace('\\', '/', $nom));
        $nom = Str::limit(trim(pathinfo($nom, PATHINFO_FILENAME)), 210, '') ?: 'justificatif';
        $nom .= '.'.$extension;

        $disque = Storage::disk('justificatifs');
        $entrepriseId = $entite->entreprise_id;
        $chemin = null;
        try {
            return DB::transaction(function () use ($entrepriseId, $userId, $entite, $fichier, $mime, $extension, $nom, $empreinte, $idDepot, $disque, &$chemin) {
                $entite = $entite->newQuery()->where('entreprise_id', $entrepriseId)->lockForUpdate()->findOrFail($entite->id);
                if ($idDepot !== null) {
                    $rejeu = $entite->justificatif()->withTrashed()->where('id_depot', $idDepot)->first();
                    if ($rejeu !== null) {
                        abort_if($rejeu->trashed(), 410, 'Ce dépôt a été supprimé. Sélectionnez à nouveau le fichier pour le joindre.');
                        abort_unless(hash_equals($rejeu->sha256, $empreinte), 409, 'Ce dépôt correspond à un autre fichier.');

                        return $rejeu;
                    }
                }
                $existant = $entite->justificatif()->first();
                if ($existant !== null) {
                    abort_unless($idDepot === null && hash_equals($existant->sha256, $empreinte), 409, 'Un justificatif est déjà archivé pour cette opération.');

                    return $existant;
                }

                $dateOperation = match ($entite::class) {
                    Depense::class => $entite->date_depense,
                    ReceptionFournisseur::class => $entite->created_at,
                    RetourFournisseur::class => $entite->date_avoir,
                };
                $fichierStocke = Str::uuid().'.'.$extension;
                $dossier = $entrepriseId.'/'.$dateOperation->format('Y');
                $chemin = $dossier.'/'.$fichierStocke;
                $disque->putFileAs($dossier, $fichier, $fichierStocke);
                $origineConservation = max($dateOperation->toDateString(), now()->toDateString());
                $document = $entite->justificatif()->create([
                    'entreprise_id' => $entrepriseId,
                    'user_id' => $userId,
                    'id_depot' => $idDepot,
                    'nom' => $nom,
                    'type_mime' => $mime,
                    'taille_octets' => $fichier->getSize(),
                    'sha256' => $empreinte,
                    'chemin' => $chemin,
                    'conserver_jusqu_au' => CarbonImmutable::parse($origineConservation)->endOfYear()->addYears(10)->toDateString(),
                ]);
                self::logSuccess('create', 'DocumentJustificatif', $document->id, null, $document->toArray(), $entrepriseId);

                return $document->refresh();
            });
        } catch (Throwable $erreur) {
            if ($chemin !== null) {
                try {
                    $disque->delete($chemin);
                } catch (Throwable $nettoyage) {
                    report($nettoyage);
                }
            }
            throw $erreur;
        }
    }

    public function supprimer(Depense|ReceptionFournisseur|RetourFournisseur $entite, int $documentId): void
    {
        DB::transaction(function () use ($entite, $documentId) {
            $entite = $entite->newQuery()->where('entreprise_id', $entite->entreprise_id)->lockForUpdate()->findOrFail($entite->id);
            $document = $entite->justificatif()->withTrashed()->whereKey($documentId)->firstOrFail();
            if ($document->trashed()) {
                return;
            }

            $avant = $document->toArray();
            $document->delete();
            self::logSuccess('delete', 'DocumentJustificatif', $document->id, $avant, [
                'deleted_at' => $document->deleted_at->toIso8601String(),
            ], $entite->entreprise_id);
        });
    }

    public function telecharger(DocumentJustificatif $document): StreamedResponse
    {
        $disque = Storage::disk('justificatifs');
        abort_unless($disque->exists($document->chemin), 409, 'Le fichier original est indisponible.');
        $empreinte = hash_file('sha256', $disque->path($document->chemin));
        abort_unless($empreinte !== false && hash_equals($document->sha256, $empreinte), 409, 'L’intégrité du justificatif ne correspond plus à l’original.');

        self::logSuccess('download', 'DocumentJustificatif', $document->id, null, ['sha256' => $document->sha256], $document->entreprise_id);

        return $disque->download($document->chemin, $document->nom, [
            'Content-Type' => $document->type_mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
