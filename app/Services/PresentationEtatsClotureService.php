<?php

namespace App\Services;

use App\Models\ExerciceComptable;

class PresentationEtatsClotureService
{
    public function __construct(
        private readonly BilanDetailleService $bilan,
        private readonly CompteResultatSyscohadaService $resultat,
        private readonly TableauFluxTresorerieService $flux,
    ) {}

    public function preparer(ExerciceComptable $exercice, array $cloture, ?array $saisieFlux = null): array
    {
        $precedent = ExerciceComptable::where('entreprise_id', $exercice->entreprise_id)
            ->where('statut', 'cloture')
            ->where('date_fin', $exercice->date_debut->subDay()->toDateString())
            ->when($exercice->date_cloture, fn ($query, $date) => $query->where('date_cloture', '<=', $date))
            ->first(['date_debut', 'date_fin', 'cloture']);

        return $this->calculer($cloture, $precedent, $saisieFlux);
    }

    public function pourLecture(ExerciceComptable $exercice): array
    {
        $cloture = $exercice->cloture;
        $cloture['presentation'] ??= $this->preparer($exercice, $cloture);

        return $cloture;
    }

    private function calculer(array $cloture, ?ExerciceComptable $precedent, ?array $saisieFlux): array
    {
        $cloturePrecedente = $precedent?->cloture;
        if ($cloturePrecedente === null || $cloturePrecedente['devise'] !== $cloture['devise']) {
            $cloturePrecedente = $precedent = null;
        }

        $tableauPrecedent = $cloturePrecedente['presentation']['tableau_flux'] ?? null;

        return [
            'comparatif' => $precedent === null ? null : [
                'date_debut' => $precedent->date_debut->toDateString(),
                'date_fin' => $precedent->date_fin->toDateString(),
            ],
            'bilan' => $this->bilan->calculer($cloture['balance'], $cloturePrecedente['balance'] ?? null),
            'compte_resultat' => $this->resultat->calculer($cloture['resultat'], $cloturePrecedente['resultat'] ?? null),
            'tableau_flux' => $this->flux->calculer($cloture, $saisieFlux, ($tableauPrecedent['renseigne'] ?? false) ? $tableauPrecedent : null),
        ];
    }
}
