<?php

namespace App\Services;

use App\Models\Configuration;
use App\Models\DeclarationTva;
use App\Models\Depense;
use App\Models\Facture;
use App\Models\ReceptionFournisseur;
use App\Models\RetourFournisseur;
use App\Models\Vente;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TvaService
{
    public function __construct(
        private NumerotationService $numerotation,
        private TresorerieService $tresorerie,
    ) {}

    /**
     * Calcule les agrégats TVA SYSCOHADA (443 collectée, 445 déductible, 444 nette)
     * pour une entreprise sur une période donnée.
     */
    public function calculerPeriode(int $entrepriseId, Carbon $debut, Carbon $fin, ?float $creditAnterieurOverride = null): array
    {
        $config = Configuration::where('entreprise_id', $entrepriseId)->first();

        // 1. Ventes validées (hors avoirs) sur la période
        $ventesStats = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'vente')
            ->where('statut', 'validee')
            ->whereBetween('created_at', [$debut->copy()->startOfDay(), $fin->copy()->endOfDay()])
            ->selectRaw('
                COALESCE(SUM(CASE WHEN total_ht > 0 THEN total_ht ELSE total END), 0) as ca_ht,
                COALESCE(SUM(tva_montant), 0) as tva_collectee
            ')
            ->first();

        // 2. Avoirs validés venant en déduction de la TVA collectée
        $avoirsStats = Vente::where('entreprise_id', $entrepriseId)
            ->where('type', 'avoir')
            ->where('statut', 'validee')
            ->whereBetween('created_at', [$debut->copy()->startOfDay(), $fin->copy()->endOfDay()])
            ->selectRaw('
                COALESCE(SUM(CASE WHEN total_ht > 0 THEN total_ht ELSE total END), 0) as ca_ht,
                COALESCE(SUM(tva_montant), 0) as tva_avoirs
            ')
            ->first();

        // 3. Factures autonomes (sans vente_id pour éviter le double comptage)
        $facturesStats = Facture::where('entreprise_id', $entrepriseId)
            ->whereNull('vente_id')
            ->whereNotIn('statut', ['brouillon', 'annulee'])
            ->whereBetween('date_emission', [$debut->toDateString(), $fin->toDateString()])
            ->selectRaw('
                COALESCE(SUM(total_ht), 0) as ca_ht,
                COALESCE(SUM(tva), 0) as tva_collectee
            ')
            ->first();

        $caHt = max(
            0.0,
            round(
                (float) ($ventesStats->ca_ht ?? 0)
                - (float) ($avoirsStats->ca_ht ?? 0)
                + (float) ($facturesStats->ca_ht ?? 0),
                2
            )
        );

        $tvaCollectee = max(
            0.0,
            round(
                (float) ($ventesStats->tva_collectee ?? 0)
                - (float) ($avoirsStats->tva_avoirs ?? 0)
                + (float) ($facturesStats->tva_collectee ?? 0),
                2
            )
        );

        // 4. TVA déductible sur achats fournisseurs (445)
        $tvaAchats = (float) ReceptionFournisseur::where('entreprise_id', $entrepriseId)
            ->whereBetween('created_at', [$debut->copy()->startOfDay(), $fin->copy()->endOfDay()])
            ->sum('tva_montant');
        $tvaAchats -= (float) RetourFournisseur::where('entreprise_id', $entrepriseId)
            ->whereDate('date_avoir', '>=', $debut->toDateString())->whereDate('date_avoir', '<=', $fin->toDateString())
            ->sum('tva_montant');

        // 5. TVA déductible sur charges et dépenses (445)
        $tvaDepenses = (float) Depense::where('entreprise_id', $entrepriseId)
            ->whereIn('statut', ['validee', 'payee'])
            ->whereBetween('date_depense', [$debut->toDateString(), $fin->toDateString()])
            ->sum('tva_montant');

        $tvaDeductibleTotale = round($tvaAchats + $tvaDepenses, 2);

        // 6. Crédit de TVA reporté de la déclaration précédente
        if ($creditAnterieurOverride !== null) {
            $creditAnterieur = max(0.0, round($creditAnterieurOverride, 2));
        } else {
            $precedente = DeclarationTva::where('entreprise_id', $entrepriseId)
                ->whereDate('periode_fin', '<', $debut->toDateString())
                ->orderByDesc('periode_fin')
                ->first();
            $creditAnterieur = (float) ($precedente?->credit_tva_a_reporter ?? 0);
        }

        $soldeNet         = round($tvaCollectee - ($tvaDeductibleTotale + $creditAnterieur), 2);
        $tvaNetteAPayer   = $soldeNet > 0 ? $soldeNet : 0.0;
        $creditAReporter  = $soldeNet < 0 ? abs($soldeNet) : 0.0;

        return [
            'tva_activee'             => (bool) ($config?->tva_activee ?? false),
            'taux_tva_defaut'         => (float) ($config?->taux_tva_defaut ?? 18.0),
            'periode_debut'           => $debut->toDateString(),
            'periode_fin'             => $fin->toDateString(),
            'chiffre_affaires_ht'     => $caHt,
            'tva_collectee'           => $tvaCollectee,
            'tva_deductible_achats'   => round($tvaAchats, 2),
            'tva_deductible_depenses' => round($tvaDepenses, 2),
            'tva_deductible_totale'   => $tvaDeductibleTotale,
            'credit_tva_anterieur'    => $creditAnterieur,
            'tva_nette_a_payer'       => round($tvaNetteAPayer, 2),
            'credit_tva_a_reporter'   => round($creditAReporter, 2),
        ];
    }

    /**
     * Crée et persiste une déclaration TVA sur la période fournie.
     */
    public function creerDeclaration(int $entrepriseId, int $userId, array $data): DeclarationTva
    {
        $debut = Carbon::parse($data['periode_debut']);
        $fin   = Carbon::parse($data['periode_fin']);

        if ($fin->lt($debut)) {
            throw ValidationException::withMessages([
                'periode_fin' => ['La date de fin doit être postérieure ou égale à la date de début.'],
            ]);
        }

        $calcul = $this->calculerPeriode(
            $entrepriseId,
            $debut,
            $fin,
            isset($data['credit_tva_anterieur']) ? (float) $data['credit_tva_anterieur'] : null
        );

        return DB::transaction(function () use ($entrepriseId, $userId, $data, $calcul) {
            $numero = $this->numerotation->suivant($entrepriseId, 'declaration_tva');
            $statut = $data['statut'] ?? 'brouillon';

            return DeclarationTva::create([
                'entreprise_id'           => $entrepriseId,
                'id_local'                => $data['id_local'] ?? null,
                'numero'                  => $numero,
                'periode_debut'           => $calcul['periode_debut'],
                'periode_fin'             => $calcul['periode_fin'],
                'chiffre_affaires_ht'     => $calcul['chiffre_affaires_ht'],
                'tva_collectee'           => $calcul['tva_collectee'],
                'tva_deductible_achats'   => $calcul['tva_deductible_achats'],
                'tva_deductible_depenses' => $calcul['tva_deductible_depenses'],
                'tva_deductible_totale'   => $calcul['tva_deductible_totale'],
                'credit_tva_anterieur'    => $calcul['credit_tva_anterieur'],
                'tva_nette_a_payer'       => $calcul['tva_nette_a_payer'],
                'credit_tva_a_reporter'   => $calcul['credit_tva_a_reporter'],
                'statut'                  => $statut,
                'date_declaration'        => $statut !== 'brouillon' ? ($data['date_declaration'] ?? now()->toDateString()) : null,
                'notes'                   => $data['notes'] ?? null,
                'user_id'                 => $userId,
            ]);
        });
    }

    /**
     * Valide le dépôt d'une déclaration de TVA.
     */
    public function declarer(DeclarationTva $declaration, ?string $dateDeclaration = null): DeclarationTva
    {
        if ($declaration->statut === 'payee') {
            throw ValidationException::withMessages([
                'statut' => ['Une déclaration déjà payée ne peut pas repasser au statut déclarée.'],
            ]);
        }

        $declaration->update([
            'statut'           => 'declaree',
            'date_declaration' => $dateDeclaration ?? $declaration->date_declaration?->toDateString() ?? now()->toDateString(),
        ]);

        return $declaration->fresh();
    }

    /**
     * Enregistre le paiement de la TVA nette et crée le mouvement de trésorerie correspondant.
     */
    public function payer(DeclarationTva $declaration, int $userId, array $data): DeclarationTva
    {
        if ($declaration->statut === 'payee') {
            throw ValidationException::withMessages([
                'statut' => ['Cette déclaration est déjà marquée comme payée.'],
            ]);
        }

        return DB::transaction(function () use ($declaration, $userId, $data) {
            $mode = $data['mode_paiement'] ?? 'virement';
            $datePaiement = $data['date_paiement'] ?? now()->toDateString();

            $compte = $this->tresorerie->resoudreCompte(
                $declaration->entreprise_id,
                $mode,
                isset($data['compte_tresorerie_id']) ? (int) $data['compte_tresorerie_id'] : null
            );

            $declaration->update([
                'statut'               => 'payee',
                'date_declaration'     => $declaration->date_declaration?->toDateString() ?? $datePaiement,
                'date_paiement'        => $datePaiement,
                'mode_paiement'        => $mode,
                'compte_tresorerie_id' => $compte?->id,
            ]);

            $this->tresorerie->enregistrerPourDeclarationTva(
                $declaration->fresh(),
                $userId,
                $compte?->id
            );

            return $declaration->fresh(['compteTresorerie', 'user']);
        });
    }
}
