<?php

namespace App\Services;

use App\Models\Amortissement;
use App\Models\Immobilisation;
use App\Traits\Auditable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AmortissementService
{
    use Auditable;

    /** Le jour de mise en service est inclus. Les arrondis portent sur le cumul. */
    public function calculer(Immobilisation $bien, CarbonImmutable $date): array
    {
        $valeur = (int) round((float) $bien->valeur_acquisition * 100);
        $residuelle = (int) round((float) $bien->valeur_residuelle * 100);
        $debut = $bien->date_mise_en_service;
        $cumul = 0;

        if ($bien->duree_mois > 0 && $date >= $debut) {
            $fin = $debut->addMonthsNoOverflow($bien->duree_mois);
            $duree = (int) $debut->diffInDays($fin);
            $jours = (int) $debut->diffInDays(min($date->addDay(), $fin));
            $cumul = intdiv(($valeur - $residuelle) * $jours + intdiv($duree, 2), $duree);
        }

        return [
            'cumul' => $cumul / 100,
            'valeur_nette_comptable' => ($date >= $bien->date_acquisition ? $valeur - $cumul : 0) / 100,
        ];
    }

    public function enregistrer(Immobilisation $bien, CarbonImmutable $fin, int $userId): Amortissement
    {
        return DB::transaction(function () use ($bien, $fin, $userId) {
            $bien = Immobilisation::where('entreprise_id', $bien->entreprise_id)
                ->lockForUpdate()->findOrFail($bien->id);

            $existant = $bien->amortissements()->whereDate('periode_fin', $fin->toDateString())->first();
            if ($existant) {
                return $existant;
            }

            $derniere = $bien->amortissements()->latest('periode_fin')->first();
            $debut = $derniere?->periode_fin->addDay() ?? $bien->date_mise_en_service;

            if ($fin < $debut || $fin > CarbonImmutable::today()) {
                throw ValidationException::withMessages([
                    'periode_fin' => 'Choisissez une date entre le début de la prochaine période et aujourd’hui.',
                ]);
            }

            $calcul = $this->calculer($bien, $fin);
            $dotation = round($calcul['cumul'] - (float) ($derniere?->cumul ?? 0), 2);
            if ($bien->annulee || $dotation <= 0) {
                throw ValidationException::withMessages(['periode_fin' => 'Aucune dotation à enregistrer à cette date.']);
            }

            $amortissement = $bien->amortissements()->create([
                ...$calcul,
                'entreprise_id' => $bien->entreprise_id,
                'periode_debut' => $debut,
                'periode_fin' => $fin,
                'dotation' => $dotation,
                'user_id' => $userId,
            ]);
            if ($derniere === null) {
                $bien->touch();
            }
            self::logSuccess('create', 'Amortissement', $amortissement->id, null, $amortissement->toArray());

            return $amortissement;
        });
    }
}
