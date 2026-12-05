<?php

namespace App\Services;

use App\Models\CompteTresorerie;
use App\Models\Depense;
use App\Models\ExerciceComptable;
use App\Models\Facture;
use App\Models\MouvementTresorerie;
use App\Models\PaiementDetteFournisseur;
use App\Models\PaiementFacture;
use App\Models\PaiementVente;
use App\Models\ReceptionFournisseur;
use App\Models\RetourFournisseur;
use App\Models\UtilisationAvoirFournisseur;
use App\Models\Vente;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MouvementsComptablesOdishaService
{
    private const CLIENT = ['411', 'Clients'];

    private const FOURNISSEUR = ['401', 'Fournisseurs'];

    private const VENTES = ['701', 'Ventes de marchandises'];

    private const TVA_COLLECTEE = ['4431', 'TVA facturée sur ventes'];

    private const COMPTES_TRESORERIE = [
        'banque' => ['521', 'Banques'],
        'caisse' => ['571', 'Caisse'],
        'mobile_money' => ['551', 'Monnaie électronique'],
    ];

    public function __construct(private readonly TresorerieService $tresorerie) {}

    public function proposer(ExerciceComptable $exercice, string $devise): array
    {
        $entreprise = $exercice->entreprise_id;
        $jours = [$exercice->date_debut->toDateString(), $exercice->date_fin->addDay()->toDateString()];
        $comptes = [];
        $aVerifier = [];

        $ventes = Vente::where('entreprise_id', $entreprise)->where('statut', 'validee');
        $this->surPeriode(clone $ventes, 'created_at', $jours)->with('venteOrigine:id,montant_paye')
            ->addSelect(['remboursement_enregistre' => MouvementTresorerie::where('entreprise_id', $entreprise)
                ->where('source_type', 'avoir_vente')->whereColumn('source_id', 'ventes.id')->select('id')->limit(1)])
            ->withSum(['paiements as total_reglements' => fn ($query) => $query->where('mode_paiement', '!=', 'credit')], 'montant')
            ->eachById(function (Vente $vente) use (&$comptes, &$aVerifier) {
                $this->comptabiliserVente($comptes, $aVerifier, $vente->total, $vente->tva_montant, $vente->type === 'avoir');
                if ($vente->type === 'avoir') {
                    if ($vente->venteOrigine?->montant_paye > 0 && $vente->remboursement_enregistre === null) {
                        $this->signaler($aVerifier, 'Avoirs sur ventes réglées dont le remboursement reste à vérifier', $vente->id,
                            $vente->numero, ['Montant de l’avoir' => (float) $vente->total]);
                    }
                } elseif ($this->centimes($vente->montant_paye) > $this->centimes($vente->total_reglements)) {
                    $this->signaler($aVerifier, 'Ventes avec un montant payé sans détail suffisant de règlement', $vente->id,
                        $vente->numero, ['Montant indiqué payé' => (float) $vente->montant_paye, 'Règlements détaillés' => (float) $vente->total_reglements]);
                }
            });

        $factures = Facture::where('entreprise_id', $entreprise)->whereNotIn('statut', ['brouillon', 'annulee']);
        $this->surPeriode(clone $factures, 'date_emission', $jours)->whereNull('vente_id')
            ->withSum(['paiements as total_reglements' => fn ($query) => $query->where('mode_paiement', '!=', 'credit')], 'montant')
            ->eachById(function (Facture $facture) use (&$comptes, &$aVerifier) {
                $this->comptabiliserVente($comptes, $aVerifier, $facture->total_ttc, $facture->tva, false);
                if ($this->centimes($facture->montant_paye) > $this->centimes($facture->total_reglements)) {
                    $this->signaler($aVerifier, 'Factures autonomes avec un montant payé sans détail suffisant de règlement', $facture->id,
                        $facture->numero, ['Montant indiqué payé' => (float) $facture->montant_paye, 'Règlements détaillés' => (float) $facture->total_reglements]);
                }
            });

        $receptions = ReceptionFournisseur::where('entreprise_id', $entreprise);
        $this->surPeriode(clone $receptions, 'created_at', $jours)->withSum('paiements as total_reglements', 'montant')
            ->eachById(function (ReceptionFournisseur $reception) use (&$comptes, &$aVerifier) {
                $this->comptabiliserAchat($comptes, $aVerifier, $reception->montant_total, $reception->tva_montant,
                    ['601', 'Achats de marchandises'], ['4452', 'TVA récupérable sur achats'], self::FOURNISSEUR);
                if ($this->centimes($reception->montant_paye) > $this->centimes($reception->total_reglements)) {
                    $this->signaler($aVerifier, 'Réceptions avec un montant payé sans détail suffisant de règlement', $reception->id,
                        $reception->numero, ['Montant indiqué payé' => (float) $reception->montant_paye, 'Règlements détaillés' => (float) $reception->total_reglements]);
                }
            });

        $this->surPeriode(RetourFournisseur::where('entreprise_id', $entreprise), 'date_avoir', $jours)
            ->eachById(function (RetourFournisseur $retour) use (&$comptes) {
                $this->ecriture($comptes, self::FOURNISSEUR, ['601', 'Achats de marchandises'], $this->centimes($retour->montant_ht));
                $this->ecriture($comptes, self::FOURNISSEUR, ['4452', 'TVA récupérable sur achats'], $this->centimes($retour->tva_montant));
            });

        $this->depenses($entreprise, $jours, $devise, $comptes, $aVerifier);
        $reglementsVentes = $this->surPeriode(PaiementVente::query(), 'created_at', $jours)
            ->whereIn('vente_id', (clone $ventes)->where('type', 'vente')->select('id'));
        $this->reglements($reglementsVentes, $entreprise, $devise, 'paiement_vente', true, $comptes, $aVerifier);
        $reglementsFactures = $this->surPeriode(PaiementFacture::query(), 'created_at', $jours)
            ->whereIn('facture_id', (clone $factures)->whereNull('vente_id')->select('id'));
        $this->reglements($reglementsFactures, $entreprise, $devise, 'paiement_facture', true, $comptes, $aVerifier);
        $reglementsLies = $this->surPeriode(PaiementFacture::query(), 'created_at', $jours)
            ->whereIn('facture_id', (clone $factures)->whereNotNull('vente_id')->select('id'))
            ->where('mode_paiement', '!=', 'credit')->where('montant', '>', 0);
        $reglementsLies->eachById(function (PaiementFacture $paiement) use (&$aVerifier) {
            $this->signaler($aVerifier, 'Règlements saisis sur une facture liée à rapprocher des règlements de vente', $paiement->id,
                'Facture #'.$paiement->facture_id, ['Montant du règlement' => (float) $paiement->montant]);
        });
        $reglementsFournisseurs = $this->surPeriode(PaiementDetteFournisseur::query(), 'date_paiement', $jours)
            ->whereIn('reception_fournisseur_id', $receptions->select('id'));
        $this->reglements($reglementsFournisseurs, $entreprise, $devise, 'paiement_fournisseur', false, $comptes, $aVerifier);
        $this->autresMouvements($exercice, $jours, $devise, $ventes, $comptes, $aVerifier);

        ksort($comptes, SORT_STRING);
        ksort($aVerifier, SORT_STRING);
        $lignes = [];
        foreach ($comptes as $code => [$libelle, $debit, $credit]) {
            $lignes[] = [
                'compte_syscohada' => (string) $code,
                'libelle' => $libelle,
                'debit' => number_format($debit / 100, 2, '.', ''),
                'credit' => number_format($credit / 100, 2, '.', ''),
            ];
        }
        $proposition = ['mouvements' => $lignes, 'a_verifier' => array_values($aVerifier)];

        return $proposition + ['empreinte' => hash('sha256', json_encode([
            $exercice->id, $exercice->version, $devise, $proposition,
        ], JSON_THROW_ON_ERROR))];
    }

    private function depenses(int $entreprise, array $jours, string $devise, array &$comptes, array &$aVerifier): void
    {
        $this->surPeriode(Depense::where('entreprise_id', $entreprise), 'date_depense', $jours)
            ->whereIn('statut', ['validee', 'payee'])->with('categorie:id,nom,code_syscohada')
            ->chunkById(500, function ($depenses) use ($entreprise, $devise, &$comptes, &$aVerifier) {
                $mouvements = $this->mouvementsAssocies($entreprise, 'depense', $depenses->modelKeys());
                foreach ($depenses as $depense) {
                    $code = $depense->categorie?->code_syscohada ?? '';
                    if (! preg_match('/^6[0-9]{2,7}$/D', $code)) {
                        $this->signaler($aVerifier, 'Dépenses dont le compte de charge doit être renseigné', $depense->id,
                            $depense->numero, ['Montant TTC' => (float) $depense->montant_ttc]);

                        continue;
                    }
                    $tiers = $depense->fournisseur_id ? self::FOURNISSEUR : ['4712', 'Créditeurs divers'];
                    $tva = match (substr($code, 0, 2)) {
                        '60' => ['4452', 'TVA récupérable sur achats'],
                        '61' => ['4453', 'TVA récupérable sur transport'],
                        default => ['4454', 'TVA récupérable sur services extérieurs'],
                    };
                    $this->comptabiliserAchat($comptes, $aVerifier, $depense->montant_ttc, $depense->tva_montant,
                        [$code, $depense->categorie->nom], $tva, $tiers);
                    if ($depense->mode_paiement !== 'credit' && $this->centimes($depense->montant_ttc) > 0) {
                        $caisse = $this->compteTresorerie($mouvements->get($depense->id)?->compte, $depense->mode_paiement, $devise);
                        if ($caisse === null) {
                            $this->signaler($aVerifier, 'Règlements de dépenses dont le compte de trésorerie reste à vérifier', $depense->id,
                                $depense->numero, ['Montant TTC' => (float) $depense->montant_ttc, 'Mode de paiement' => $depense->mode_paiement]);
                        } else {
                            $this->ecriture($comptes, $tiers, $caisse, $this->centimes($depense->montant_ttc));
                        }
                    }
                }
            });
    }

    private function reglements(Builder $query, int $entreprise, string $devise, string $source, bool $entree, array &$comptes, array &$aVerifier): void
    {
        $query->where('mode_paiement', '!=', 'credit')->where('montant', '>', 0)
            ->chunkById(500, function ($paiements) use ($entreprise, $devise, $source, $entree, &$comptes, &$aVerifier) {
                $mouvements = $this->mouvementsAssocies($entreprise, $source, $paiements->modelKeys());
                foreach ($paiements as $paiement) {
                    $caisse = $this->compteTresorerie($mouvements->get($paiement->id)?->compte, $paiement->mode_paiement, $devise);
                    if ($caisse === null) {
                        $reference = match ($source) {
                            'paiement_vente' => 'Vente #'.$paiement->vente_id,
                            'paiement_facture' => 'Facture #'.$paiement->facture_id,
                            'paiement_fournisseur' => 'Réception #'.$paiement->reception_fournisseur_id,
                        };
                        $this->signaler($aVerifier, 'Règlements dont le compte de trésorerie reste à vérifier', $paiement->id,
                            $reference, ['Montant du règlement' => (float) $paiement->montant, 'Mode de paiement' => $paiement->mode_paiement]);

                        continue;
                    }
                    $this->ecriture($comptes, $entree ? $caisse : self::FOURNISSEUR, $entree ? self::CLIENT : $caisse, $this->centimes($paiement->montant));
                }
            });
    }

    private function autresMouvements(ExerciceComptable $exercice, array $jours, string $devise, Builder $ventes, array &$comptes, array &$aVerifier): void
    {
        $capital = $exercice->soldes()->where(fn ($query) => $query
            ->where('compte_syscohada', 'like', '101%')->orWhere('compte_syscohada', 'like', '102%')->orWhere('compte_syscohada', 'like', '103%'))
            ->limit(2)->get();
        $compteCapital = $capital->count() === 1 ? [$capital[0]->compte_syscohada, $capital[0]->libelle] : ['101', 'Capital social'];
        $remboursements = MouvementTresorerie::where('entreprise_id', $exercice->entreprise_id)
            ->where('source_type', 'avoir_vente')->whereIn('source_id', (clone $ventes)->where('type', 'avoir')->select('id'))
            ->selectRaw('MIN(id)')->groupBy('source_id');
        $this->surPeriode(MouvementTresorerie::where('entreprise_id', $exercice->entreprise_id), 'date_mouvement', $jours)
            ->where(fn ($query) => $query->whereNull('source_type')->orWhereIn('source_type', [
                'declaration_tva', 'virement_interne', UtilisationAvoirFournisseur::SOURCE_REMBOURSEMENT,
            ])
                ->orWhereIn('id', $remboursements))
            ->with(['compte:id,type,devise', 'compteDestination:id,type,devise'])
            ->eachById(function (MouvementTresorerie $mouvement) use ($devise, $compteCapital, &$comptes, &$aVerifier) {
                $entree = $mouvement->sens === 'entree';
                $contrepartie = match ($mouvement->source_type ?? $mouvement->type_operation) {
                    'avoir_vente' => $entree ? null : self::CLIENT,
                    UtilisationAvoirFournisseur::SOURCE_REMBOURSEMENT => $entree ? self::FOURNISSEUR : null,
                    'declaration_tva' => $entree ? null : ['4441', 'État, TVA due'],
                    'virement_interne' => $mouvement->compteDestination?->devise === $devise ? ['585', 'Virements de fonds'] : null,
                    'apport_capital' => $entree ? $compteCapital : null,
                    'emprunt' => $entree ? ['162', 'Emprunts'] : null,
                    'remboursement_emprunt' => $entree ? null : ['162', 'Emprunts'],
                    'frais_bancaire' => $entree ? null : ['631', 'Frais bancaires'],
                    default => null,
                };
                $caisse = $this->compteTresorerie($mouvement->compte, null, $devise);
                if ($contrepartie === null || $caisse === null) {
                    $this->signaler($aVerifier, 'Mouvements de trésorerie à rapprocher ou à affecter manuellement', $mouvement->id,
                        'Mouvement #'.$mouvement->id, ['Libellé' => $mouvement->libelle, 'Montant' => $mouvement->montant.' '.($mouvement->compte?->devise ?? '')]);

                    return;
                }
                $this->ecriture($comptes, $entree ? $caisse : $contrepartie, $entree ? $contrepartie : $caisse, $this->centimes($mouvement->montant));
            });
    }

    private function comptabiliserVente(array &$comptes, array &$aVerifier, mixed $total, mixed $taxe, bool $avoir): void
    {
        $ttc = $this->centimes($total);
        $tva = $this->centimes($taxe);
        if (! $this->montantsValides($ttc, $tva, $aVerifier)) {
            return;
        }
        $this->ecriture($comptes, $avoir ? self::VENTES : self::CLIENT, $avoir ? self::CLIENT : self::VENTES, $ttc - $tva);
        $this->ecriture($comptes, $avoir ? self::TVA_COLLECTEE : self::CLIENT, $avoir ? self::CLIENT : self::TVA_COLLECTEE, $tva);
    }

    private function comptabiliserAchat(array &$comptes, array &$aVerifier, mixed $total, mixed $taxe, array $charge, array $tvaDeductible, array $tiers): void
    {
        $ttc = $this->centimes($total);
        $tva = $this->centimes($taxe);
        if ($this->montantsValides($ttc, $tva, $aVerifier)) {
            $this->ecriture($comptes, $charge, $tiers, $ttc - $tva);
            $this->ecriture($comptes, $tvaDeductible, $tiers, $tva);
        }
    }

    private function montantsValides(int $ttc, int $tva, array &$aVerifier): bool
    {
        if ($ttc < 0 || $tva < 0 || $tva > $ttc) {
            $this->signaler($aVerifier, 'Opérations dont les montants TTC et TVA doivent être vérifiés');

            return false;
        }

        return true;
    }

    private function mouvementsAssocies(int $entreprise, string $source, array $ids): Collection
    {
        return MouvementTresorerie::where('entreprise_id', $entreprise)->where('source_type', $source)->whereIn('source_id', $ids)
            ->with('compte:id,type,devise')->orderBy('id')->get()->unique('source_id')->keyBy('source_id');
    }

    private function compteTresorerie(?CompteTresorerie $compte, ?string $mode, string $devise): ?array
    {
        if ($compte !== null && $compte->devise !== $devise) {
            return null;
        }
        $type = $compte?->type ?? ($mode !== null ? $this->tresorerie->typeComptePourMode($mode) : null);

        return self::COMPTES_TRESORERIE[$type] ?? null;
    }

    private function ecriture(array &$comptes, array $debit, array $credit, int $montant): void
    {
        if ($montant <= 0) {
            return;
        }
        foreach ([$debit, $credit] as [$code, $libelle]) {
            $comptes[$code] ??= [$libelle, 0, 0];
        }
        $comptes[$debit[0]][1] += $montant;
        $comptes[$credit[0]][2] += $montant;
    }

    private function signaler(array &$aVerifier, string $libelle, ?int $id = null, ?string $reference = null, array $details = []): void
    {
        $aVerifier[$libelle] ??= ['libelle' => $libelle, 'nombre' => 0, 'exemples' => [], 'operations' => []];
        $aVerifier[$libelle]['nombre']++;
        if ($id !== null && count($aVerifier[$libelle]['exemples']) < 5) {
            $aVerifier[$libelle]['exemples'][] = $id;
            $aVerifier[$libelle]['operations'][] = ['reference' => $reference ?: '#'.$id, 'details' => $details];
        }
    }

    private function centimes(mixed $montant): int
    {
        return (int) round((float) $montant * 100);
    }

    private function surPeriode(Builder $requete, string $date, array $jours): Builder
    {
        return $requete->where($date, '>=', $jours[0])->where($date, '<', $jours[1]);
    }
}
