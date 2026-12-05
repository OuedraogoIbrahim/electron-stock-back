<?php

namespace App\Services;

use App\Models\Entreprise;
use App\Models\ExerciceComptable;
use App\Models\Immobilisation;
use App\Models\MouvementTresorerie;
use App\Traits\Auditable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClotureExerciceService
{
    use Auditable;

    public function __construct(
        private readonly AmortissementService $amortissement,
        private readonly PresentationEtatsClotureService $presentation,
        private readonly MouvementsComptablesOdishaService $mouvementsOdisha,
    ) {}

    public function dateEchue(ExerciceComptable $exercice): bool
    {
        return $exercice->date_fin < CarbonImmutable::today();
    }

    public function apercu(ExerciceComptable $exercice, array $donnees): array
    {
        abort_if($exercice->statut !== 'ouvert', 409, 'Ouvrez l’exercice avant de préparer sa clôture.');
        abort_if($exercice->version !== (int) $donnees['version'], 409, 'Rechargez cet exercice avant de continuer.');
        $devise = Entreprise::findOrFail($exercice->entreprise_id)->configuration?->devise_defaut ?? 'XOF';
        $proposition = null;
        if (isset($donnees['empreinte_mouvements'])) {
            $proposition = $this->mouvementsOdisha->proposer($exercice, $devise);
            abort_unless(hash_equals($proposition['empreinte'], $donnees['empreinte_mouvements']), 409,
                'Les opérations Odisha ont changé. Actualisez la proposition avant de clôturer.');
        }

        $comptes = [];
        foreach ($exercice->soldes as $solde) {
            self::ajouter($comptes, $solde->compte_syscohada, $solde->libelle, 'ouverture', self::centimes($solde->debit), self::centimes($solde->credit));
        }

        $ecart = 0;
        foreach ($donnees['mouvements'] as $ligne) {
            $debit = self::centimes($ligne['debit']);
            $credit = self::centimes($ligne['credit']);
            $ecart += $debit - $credit;
            self::ajouter($comptes, $ligne['compte_syscohada'], $ligne['libelle'], 'mouvements', $debit, $credit);
        }
        if ($ecart !== 0) {
            throw ValidationException::withMessages(['mouvements' => 'Le débit et le crédit des mouvements de l’exercice doivent être égaux.']);
        }
        foreach ($comptes as $code => $compte) {
            if (str_starts_with((string) $code, '13') && self::solde($compte) !== 0) {
                throw ValidationException::withMessages(['mouvements' => 'Renseignez l’affectation du résultat antérieur avant de solder les comptes de résultat de cet exercice.']);
            }
        }

        $stocks = $this->ajusterStocks($comptes, $donnees['stocks']);
        $dotations = $donnees['dotations_automatiques'] ? $this->ajouterDotations($exercice, $comptes) : [];
        $resultat = [];
        $resultatNet = 0;
        foreach ($comptes as $code => $compte) {
            $code = (string) $code;
            $solde = self::solde($compte);
            if ($code[0] < '6' || $solde === 0) {
                continue;
            }
            $resultat[] = ['compte' => $code, 'libelle' => $compte['libelle'], 'montant' => -$solde / 100];
            $resultatNet -= $solde;
            self::ajouter($comptes, $code, $compte['libelle'], 'resultat', max(-$solde, 0), max($solde, 0));
        }
        if ($resultatNet !== 0) {
            self::ajouter($comptes, $resultatNet > 0 ? '131' : '139', $resultatNet > 0 ? 'Résultat net bénéficiaire' : 'Résultat net déficitaire',
                'resultat', max(-$resultatNet, 0), max($resultatNet, 0));
        }
        ksort($comptes, SORT_STRING);
        usort($resultat, fn ($a, $b) => strcmp($a['compte'], $b['compte']));
        $balance = [];
        foreach ($comptes as $code => $compte) {
            $solde = self::solde($compte);
            $balance[] = [
                'compte' => (string) $code,
                'libelle' => $compte['libelle'],
                'ouverture_debit' => $compte['ouverture'][0] / 100,
                'ouverture_credit' => $compte['ouverture'][1] / 100,
                'mouvements_debit' => $compte['mouvements'][0] / 100,
                'mouvements_credit' => $compte['mouvements'][1] / 100,
                'ajustements_debit' => $compte['ajustements'][0] / 100,
                'ajustements_credit' => $compte['ajustements'][1] / 100,
                'virement_debit' => $compte['resultat'][0] / 100,
                'virement_credit' => $compte['resultat'][1] / 100,
                'solde_debit' => max($solde, 0) / 100,
                'solde_credit' => max(-$solde, 0) / 100,
            ];
        }

        $instantane = [
            'devise' => $devise,
            'stocks' => $stocks,
            'dotations' => $dotations,
            'dotations_automatiques' => (bool) $donnees['dotations_automatiques'],
            'resultat_net' => $resultatNet / 100,
            'resultat' => $resultat,
            'balance' => $balance,
            'bilan' => $this->bilan($comptes),
            'tresorerie' => $this->tresorerie($exercice, $comptes, $devise),
        ];
        $instantane['presentation'] = $this->presentation->preparer($exercice, $instantane, $donnees['flux_tresorerie'] ?? null);
        if ($proposition !== null) {
            $instantane['proposition_mouvements'] = $proposition;
        }

        return $instantane + ['empreinte' => hash('sha256', json_encode([
            $exercice->id, $exercice->version, $instantane,
        ], JSON_THROW_ON_ERROR))];
    }

    public function cloturer(int $entrepriseId, int $id, array $donnees): ExerciceComptable
    {
        return DB::transaction(function () use ($entrepriseId, $id, $donnees) {
            $exercice = ExerciceComptable::where('entreprise_id', $entrepriseId)->lockForUpdate()->findOrFail($id);
            if ($exercice->statut === 'cloture' && ($exercice->cloture['empreinte'] ?? '') === $donnees['empreinte']) {
                return $exercice->load('soldes');
            }
            abort_unless($this->dateEchue($exercice), 422, 'La clôture est disponible après la date de fin de l’exercice.');
            $cloture = $this->apercu($exercice, $donnees);
            abort_unless(hash_equals($cloture['empreinte'], $donnees['empreinte']), 409, 'Les chiffres ont changé. Recalculez l’aperçu avant de confirmer la clôture.');
            $tableauFlux = $cloture['presentation']['tableau_flux'];
            if ($tableauFlux['renseigne'] && $tableauFlux['ecart'] != 0) {
                throw ValidationException::withMessages(['flux_tresorerie' => 'Le tableau des flux doit correspondre à la trésorerie de clôture de la balance.']);
            }
            $exercice->update([
                'statut' => 'cloture', 'version' => $exercice->version + 1, 'date_cloture' => now(),
                'resultat_net' => $cloture['resultat_net'], 'cloture' => $cloture,
            ]);
            self::logSuccess('cloturer', 'ExerciceComptable', $id, ['statut' => 'ouvert'], $exercice->only('statut', 'resultat_net', 'date_cloture'), $entrepriseId);

            return $exercice->load('soldes');
        });
    }

    private function ajusterStocks(array &$comptes, array $stocks): array
    {
        $finaux = array_column($stocks, 'montant', 'compte_syscohada');
        foreach (array_keys($comptes) as $code) {
            if (str_starts_with((string) $code, '31') && ! array_key_exists($code, $finaux)) {
                throw ValidationException::withMessages(['stocks' => "Indiquez la valeur d’inventaire pour le compte {$code}, y compris si elle est nulle."]);
            }
        }
        ksort($finaux);
        $resultat = [];
        foreach ($finaux as $code => $montant) {
            $compte = $comptes[$code] ?? null;
            $initial = $compte ? $compte['ouverture'][0] - $compte['ouverture'][1] : 0;
            $avant = $compte ? self::solde($compte) : 0;
            $final = self::centimes($montant);
            $ecart = $final - $avant;
            if ($ecart !== 0) {
                self::ajouter($comptes, (string) $code, $compte['libelle'] ?? 'Stocks de marchandises', 'ajustements', max($ecart, 0), max(-$ecart, 0));
                self::ajouter($comptes, '6031', 'Variation des stocks de marchandises', 'ajustements', max(-$ecart, 0), max($ecart, 0));
            }
            $resultat[] = ['compte' => (string) $code, 'initial' => $initial / 100, 'final' => $final / 100, 'ajustement' => $ecart / 100];
        }

        return $resultat;
    }

    private function ajouterDotations(ExerciceComptable $exercice, array &$comptes): array
    {
        $biens = Immobilisation::where('entreprise_id', $exercice->entreprise_id)->where('annulee', false)
            ->whereDate('date_acquisition', '<=', $exercice->date_fin)->orderBy('id')->get();
        $groupes = [];
        $dotations = [];
        foreach ($biens as $bien) {
            $code = $bien->compte_syscohada;
            $debut = self::centimes($this->amortissement->calculer($bien, $exercice->date_debut->subDay())['cumul']);
            $fin = self::centimes($this->amortissement->calculer($bien, $exercice->date_fin)['cumul']);
            $groupes[$code] ??= ['brut' => 0, 'cumul_debut' => 0, 'dotation' => 0];
            $groupes[$code]['brut'] += self::centimes($bien->valeur_acquisition);
            $groupes[$code]['cumul_debut'] += $debut;
            $groupes[$code]['dotation'] += $fin - $debut;
            if ($fin > $debut) {
                $dotations[] = ['numero' => $bien->numero, 'libelle' => $bien->libelle, 'compte' => $code, 'montant' => ($fin - $debut) / 100];
            }
        }
        if ($dotations) {
            foreach (['6812', '6813'] as $code) {
                foreach ($comptes as $compteCode => $compte) {
                    if (str_starts_with((string) $compteCode, $code) && array_sum($compte['mouvements']) !== 0) {
                        throw ValidationException::withMessages(['dotations_automatiques' => 'Des dotations figurent dans les mouvements. Utilisez la saisie comptable pour éviter un doublon.']);
                    }
                }
            }
        }
        foreach ($groupes as $code => $groupe) {
            $code = (string) $code;
            if ($groupe['dotation'] === 0) {
                continue;
            }
            $contrepartie = '28'.substr($code, 1);
            $compteAmortissement = $comptes[$contrepartie] ?? null;
            $cumulAvantCloture = $compteAmortissement ? -self::solde($compteAmortissement) : 0;
            if (! preg_match('/^2[1-4][0-9]{1,5}$/D', $code)
                || ! isset($comptes[$code]) || self::solde($comptes[$code]) !== $groupe['brut']
                || $cumulAvantCloture !== $groupe['cumul_debut']
                || ($compteAmortissement && array_sum($compteAmortissement['mouvements']) !== 0)) {
                throw ValidationException::withMessages(['dotations_automatiques' => "Le compte {$code} et son amortissement doivent être rapprochés du registre. Vous pouvez renseigner les dotations dans les mouvements comptables."]);
            }
            $compteCharge = str_starts_with($code, '21') ? '6812' : '6813';
            self::ajouter($comptes, $compteCharge, 'Dotations aux amortissements des immobilisations', 'ajustements', $groupe['dotation'], 0);
            self::ajouter($comptes, $contrepartie, 'Amortissements des immobilisations', 'ajustements', 0, $groupe['dotation']);
        }

        return $dotations;
    }

    private function bilan(array $comptes): array
    {
        $actif = ['Immobilisations nettes' => 0, 'Stocks nets' => 0, 'Créances et autres actifs circulants' => 0, 'Trésorerie actif' => 0];
        $passif = ['Capitaux propres et ressources assimilées' => 0, 'Dettes financières et provisions' => 0, 'Dettes circulantes' => 0, 'Trésorerie passif' => 0];
        foreach ($comptes as $code => $compte) {
            $code = (string) $code;
            $solde = self::solde($compte);
            match ($code[0]) {
                '1' => str_starts_with($code, '16') || str_starts_with($code, '17') || str_starts_with($code, '18') || str_starts_with($code, '19')
                    ? $passif['Dettes financières et provisions'] -= $solde : $passif['Capitaux propres et ressources assimilées'] -= $solde,
                '2' => $actif['Immobilisations nettes'] += $solde,
                '3' => $actif['Stocks nets'] += $solde,
                '4' => $solde >= 0 || str_starts_with($code, '49') ? $actif['Créances et autres actifs circulants'] += $solde : $passif['Dettes circulantes'] -= $solde,
                '5' => $solde >= 0 || str_starts_with($code, '59') ? $actif['Trésorerie actif'] += $solde : $passif['Trésorerie passif'] -= $solde,
                default => null,
            };
        }

        return [
            'actif' => array_map(fn ($montant) => $montant / 100, $actif),
            'passif' => array_map(fn ($montant) => $montant / 100, $passif),
            'total_actif' => array_sum($actif) / 100,
            'total_passif' => array_sum($passif) / 100,
        ];
    }

    private function tresorerie(ExerciceComptable $exercice, array $comptes, string $devise): array
    {
        $initiale = $finale = 0;
        foreach ($comptes as $code => $compte) {
            if (preg_match('/^5[234567]/', (string) $code)) {
                $initiale += $compte['ouverture'][0] - $compte['ouverture'][1];
                $finale += self::solde($compte);
            }
        }
        // Les règlements fournisseur déjà enregistrés peuvent porter leur date de saisie en trésorerie.
        $dateFlux = 'COALESCE(paiement_fournisseur.date_paiement, mouvements_tresorerie.date_mouvement)';
        $flux = MouvementTresorerie::where('mouvements_tresorerie.entreprise_id', $exercice->entreprise_id)
            ->leftJoin('paiements_dette_fournisseur as paiement_fournisseur', fn ($jointure) => $jointure
                ->on('paiement_fournisseur.id', '=', 'mouvements_tresorerie.source_id')->where('mouvements_tresorerie.source_type', 'paiement_fournisseur'))
            ->whereRaw("$dateFlux >= ? AND $dateFlux < ?", [$exercice->date_debut->toDateString(), $exercice->date_fin->addDay()->toDateString()])
            ->where('type_operation', '!=', 'virement_interne')
            ->whereHas('compte', fn ($query) => $query->where('devise', $devise))
            ->selectRaw('type_operation, sens, SUM(mouvements_tresorerie.montant) AS total')->groupBy('type_operation', 'sens')
            ->orderBy('type_operation')->orderBy('sens')->get();
        $entrees = $sorties = 0;
        $operations = [];
        foreach ($flux as $ligne) {
            $montant = self::centimes($ligne->total);
            $operations[] = ['operation' => $ligne->type_operation, 'sens' => $ligne->sens, 'montant' => $montant / 100];
            if ($ligne->sens === 'entree') {
                $entrees += $montant;
            } else {
                $sorties += $montant;
            }
        }

        return [
            'initiale' => $initiale / 100, 'finale' => $finale / 100, 'entrees' => $entrees / 100, 'sorties' => $sorties / 100,
            'ecart' => ($finale - $initiale - $entrees + $sorties) / 100, 'operations' => $operations,
        ];
    }

    private static function ajouter(array &$comptes, string $code, string $libelle, string $rubrique, int $debit, int $credit): void
    {
        $comptes[$code] ??= ['libelle' => $libelle, 'ouverture' => [0, 0], 'mouvements' => [0, 0], 'ajustements' => [0, 0], 'resultat' => [0, 0]];
        $comptes[$code][$rubrique][0] += $debit;
        $comptes[$code][$rubrique][1] += $credit;
    }

    private static function solde(array $compte): int
    {
        return $compte['ouverture'][0] - $compte['ouverture'][1] + $compte['mouvements'][0] - $compte['mouvements'][1]
            + $compte['ajustements'][0] - $compte['ajustements'][1] + $compte['resultat'][0] - $compte['resultat'][1];
    }

    private static function centimes(string|int|float $montant): int
    {
        return (int) round((float) $montant * 100);
    }
}
