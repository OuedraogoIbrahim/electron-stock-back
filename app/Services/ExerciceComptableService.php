<?php

namespace App\Services;

use App\Models\ExerciceComptable;
use App\Traits\Auditable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExerciceComptableService
{
    use Auditable;

    public function enregistrerBrouillon(int $entrepriseId, int $userId, array $donnees, ?int $id = null): ExerciceComptable
    {
        return DB::transaction(function () use ($entrepriseId, $userId, $donnees, $id) {
            // Sérialiser la vérification de chevauchement pour les saisies d'une même entreprise.
            DB::table('entreprises')->where('id', $entrepriseId)->lockForUpdate()->first();
            $exercices = ExerciceComptable::where('entreprise_id', $entrepriseId);
            $exercice = $id === null
                ? new ExerciceComptable(['entreprise_id' => $entrepriseId, 'user_id' => $userId, 'statut' => 'brouillon'])
                : (clone $exercices)->lockForUpdate()->findOrFail($id);
            abort_if($exercice->statut !== 'brouillon', 409, 'Les soldes sont figés après l’ouverture de l’exercice.');
            if ($exercice->exists) {
                $this->verifierVersion($exercice, (int) $donnees['version']);
            }

            $chevauchement = $exercices->when($id !== null, fn ($query) => $query->whereKeyNot($id))
                ->whereDate('date_debut', '<=', $donnees['date_fin'])
                ->whereDate('date_fin', '>=', $donnees['date_debut'])->exists();
            if ($chevauchement) {
                throw ValidationException::withMessages(['date_debut' => 'Ces dates chevauchent un exercice de l’entreprise.']);
            }

            $soldes = $donnees['soldes'];
            $capital = 0;
            $report = 0;
            foreach ($soldes as $index => $solde) {
                $debit = $this->centimes($solde['debit']);
                $credit = $this->centimes($solde['credit']);
                if (($debit > 0) === ($credit > 0)) {
                    throw ValidationException::withMessages([
                        "soldes.$index.debit" => "Compte {$solde['compte_syscohada']}. Renseignez un montant au débit ou au crédit.",
                    ]);
                }
                $compte = $solde['compte_syscohada'];
                if (in_array(substr($compte, 0, 3), ['101', '102', '103'], true)) {
                    $capital += $credit - $debit;
                }
                if (str_starts_with($compte, '12')) {
                    $report += $credit - $debit;
                }
            }

            $avant = $exercice->exists ? $exercice->load('soldes')->toArray() : null;
            $exercice->fill([
                'date_debut' => $donnees['date_debut'],
                'date_fin' => $donnees['date_fin'],
                'capital_initial' => $capital / 100,
                'report_a_nouveau' => $report / 100,
                'version' => ($exercice->version ?? 0) + 1,
            ])->save();
            $exercice->soldes()->delete();
            $exercice->soldes()->createMany(array_map(fn ($solde) => [
                'entreprise_id' => $entrepriseId,
                ...$solde,
            ], $soldes));

            $exercice->load('soldes');
            self::logSuccess($avant === null ? 'create' : 'update', 'ExerciceComptable', $exercice->id, $avant, $exercice->toArray(), $entrepriseId);

            return $exercice;
        });
    }

    public function ouvrir(int $entrepriseId, int $id, int $version): ExerciceComptable
    {
        return DB::transaction(function () use ($entrepriseId, $id, $version) {
            $exercice = ExerciceComptable::where('entreprise_id', $entrepriseId)->lockForUpdate()->findOrFail($id)->load('soldes');
            if ($exercice->statut === 'ouvert') {
                $this->verifierVersion($exercice, $version + 1);

                return $exercice;
            }
            abort_if($exercice->statut !== 'brouillon', 409, 'Seul un exercice en brouillon peut être ouvert.');
            $this->verifierVersion($exercice, $version);

            $ecart = $exercice->soldes->sum(fn ($solde) => $this->centimes($solde->debit) - $this->centimes($solde->credit));
            if ($ecart !== 0) {
                throw ValidationException::withMessages(['soldes' => 'Le total débit doit être égal au total crédit pour ouvrir l’exercice.']);
            }

            $avant = $exercice->toArray();
            $exercice->update(['statut' => 'ouvert', 'date_ouverture' => now(), 'version' => $version + 1]);
            self::logSuccess('ouvrir', 'ExerciceComptable', $exercice->id, $avant, $exercice->toArray(), $entrepriseId);

            return $exercice;
        });
    }

    public function supprimerBrouillon(int $entrepriseId, int $id, int $version): void
    {
        DB::transaction(function () use ($entrepriseId, $id, $version) {
            $exercice = ExerciceComptable::where('entreprise_id', $entrepriseId)->lockForUpdate()->findOrFail($id);
            abort_if($exercice->statut !== 'brouillon', 409, 'Seul un exercice en brouillon peut être supprimé.');
            $this->verifierVersion($exercice, $version);
            $avant = $exercice->load('soldes')->toArray();
            $exercice->delete();
            self::logSuccess('delete', 'ExerciceComptable', $id, $avant, null, $entrepriseId);
        });
    }

    private function verifierVersion(ExerciceComptable $exercice, int $version): void
    {
        abort_if($exercice->version !== $version, 409, 'Cet exercice a changé. Rechargez la fiche pour consulter les dernières modifications.');
    }

    private function centimes(string|int|float $montant): int
    {
        return (int) round((float) $montant * 100);
    }
}
