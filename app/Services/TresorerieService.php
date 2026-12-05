<?php

namespace App\Services;

use App\Models\CompteTresorerie;
use App\Models\DeclarationTva;
use App\Models\Depense;
use App\Models\Facture;
use App\Models\MouvementTresorerie;
use App\Models\PaiementDetteFournisseur;
use App\Models\PaiementFacture;
use App\Models\PaiementVente;
use App\Models\ReceptionFournisseur;
use App\Models\Vente;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TresorerieService
{
    /**
     * Associe un mode de paiement au type de compte de trésorerie correspondant.
     */
    public function typeComptePourMode(string $modePaiement): ?string
    {
        return match ($modePaiement) {
            'especes'                   => 'caisse',
            'mobile_money'              => 'mobile_money',
            'carte', 'virement', 'cheque' => 'banque',
            default                     => null, // 'credit' n'engendre aucun mouvement immédiat
        };
    }

    /**
     * Résout le compte de trésorerie cible (explicite ou compte par défaut du mode).
     */
    public function resoudreCompte(int $entrepriseId, string $modePaiement, ?int $compteId = null): ?CompteTresorerie
    {
        if ($modePaiement === 'credit') {
            return null;
        }

        if ($compteId !== null) {
            return CompteTresorerie::where('entreprise_id', $entrepriseId)
                ->where('actif', true)
                ->find($compteId);
        }

        $type = $this->typeComptePourMode($modePaiement);
        if (! $type) {
            return null;
        }

        $compte = CompteTresorerie::where('entreprise_id', $entrepriseId)
            ->where('type', $type)
            ->where('actif', true)
            ->orderByDesc('est_defaut')
            ->orderBy('id')
            ->first();

        if (! $compte) {
            CompteTresorerie::creerComptesParDefaut($entrepriseId);
            $compte = CompteTresorerie::where('entreprise_id', $entrepriseId)
                ->where('type', $type)
                ->where('actif', true)
                ->orderByDesc('est_defaut')
                ->first();
        }

        return $compte;
    }

    /**
     * Retourne tous les comptes de trésorerie d'une entreprise avec leurs soldes calculés.
     */
    public function soldesParEntreprise(int $entrepriseId): array
    {
        $comptes = CompteTresorerie::where('entreprise_id', $entrepriseId)
            ->orderByDesc('est_defaut')
            ->orderBy('type')
            ->orderBy('id')
            ->get();

        if ($comptes->isEmpty()) {
            CompteTresorerie::creerComptesParDefaut($entrepriseId);
            $comptes = CompteTresorerie::where('entreprise_id', $entrepriseId)
                ->orderByDesc('est_defaut')
                ->orderBy('type')
                ->orderBy('id')
                ->get();
        }

        $agregats = MouvementTresorerie::where('entreprise_id', $entrepriseId)
            ->groupBy('compte_tresorerie_id')
            ->selectRaw("
                compte_tresorerie_id,
                COUNT(*) as nb_mouvements,
                COALESCE(SUM(CASE WHEN sens = 'entree' THEN montant ELSE 0 END), 0) as total_entrees,
                COALESCE(SUM(CASE WHEN sens = 'sortie' THEN montant ELSE 0 END), 0) as total_sorties
            ")
            ->get()
            ->keyBy('compte_tresorerie_id');

        $soldeGlobal = 0.0;
        $liste = $comptes->map(function (CompteTresorerie $c) use ($agregats, &$soldeGlobal) {
            $agg     = $agregats->get($c->id);
            $entrees = (float) ($agg->total_entrees ?? 0);
            $sorties = (float) ($agg->total_sorties ?? 0);
            $nbMvts  = (int) ($agg->nb_mouvements ?? 0);
            $solde   = round((float) $c->solde_initial + $entrees - $sorties, 2);

            if ($c->actif) {
                $soldeGlobal += $solde;
            }

            return [
                'id'             => $c->id,
                'entreprise_id'  => $c->entreprise_id,
                'id_local'       => $c->id_local,
                'libelle'        => $c->libelle,
                'type'           => $c->type,
                'numero_compte'  => $c->numero_compte,
                'solde_initial'  => (float) $c->solde_initial,
                'total_entrees'  => round($entrees, 2),
                'total_sorties'  => round($sorties, 2),
                'nb_mouvements'  => $nbMvts,
                'has_mouvements' => $nbMvts > 0,
                'solde_actuel'   => $solde,
                'devise'        => $c->devise,
                'est_defaut'    => (bool) $c->est_defaut,
                'actif'         => (bool) $c->actif,
            ];
        })->values()->all();

        return [
            'comptes'      => $liste,
            'solde_global' => round($soldeGlobal, 2),
        ];
    }

    /**
     * Crée un mouvement de trésorerie manuel ou automatique.
     */
    public function enregistrerMouvement(array $data): MouvementTresorerie
    {
        return DB::transaction(function () use ($data) {
            return MouvementTresorerie::create([
                'entreprise_id'         => $data['entreprise_id'],
                'id_local'              => $data['id_local'] ?? null,
                'compte_tresorerie_id'  => $data['compte_tresorerie_id'],
                'date_mouvement'        => $data['date_mouvement'] ?? now()->toDateString(),
                'sens'                  => $data['sens'],
                'montant'               => round((float) $data['montant'], 2),
                'libelle'               => $data['libelle'],
                'type_operation'        => $data['type_operation'] ?? 'autre',
                'source_type'           => $data['source_type'] ?? null,
                'source_id'             => $data['source_id'] ?? null,
                'compte_destination_id' => $data['compte_destination_id'] ?? null,
                'reference'             => $data['reference'] ?? null,
                'notes'                 => $data['notes'] ?? null,
                'user_id'               => $data['user_id'],
            ]);
        });
    }

    /**
     * Génère l'entrée de trésorerie lors d'un encaissement de vente (hors crédit).
     */
    public function enregistrerPourPaiementVente(Vente $vente, PaiementVente $paiement, ?int $compteId = null): ?MouvementTresorerie
    {
        if ($paiement->mode_paiement === 'credit' || (float) $paiement->montant <= 0) {
            return null;
        }

        $existant = MouvementTresorerie::where('entreprise_id', $vente->entreprise_id)
            ->where('source_type', 'paiement_vente')
            ->where('source_id', $paiement->id)
            ->first();

        if ($existant) {
            return $existant;
        }

        $compte = $this->resoudreCompte($vente->entreprise_id, $paiement->mode_paiement, $compteId);
        if (! $compte) {
            return null;
        }

        return $this->enregistrerMouvement([
            'entreprise_id'        => $vente->entreprise_id,
            'compte_tresorerie_id' => $compte->id,
            'date_mouvement'       => ($paiement->created_at ?? now())->toDateString(),
            'sens'                 => 'entree',
            'montant'              => (float) $paiement->montant,
            'libelle'              => "Encaissement vente {$vente->numero} ({$paiement->mode_paiement})",
            'type_operation'       => 'vente',
            'source_type'          => 'paiement_vente',
            'source_id'            => $paiement->id,
            'reference'            => $vente->numero,
            'user_id'              => $paiement->user_id ?? $vente->user_id,
        ]);
    }

    /**
     * Génère la sortie de trésorerie lors d'un avoir remboursé.
     */
    public function enregistrerPourAvoirVente(Vente $avoir, string $modePaiement = 'especes', ?int $compteId = null): ?MouvementTresorerie
    {
        if ($modePaiement === 'credit' || (float) $avoir->montant_paye <= 0) {
            return null;
        }

        $existant = MouvementTresorerie::where('entreprise_id', $avoir->entreprise_id)
            ->where('source_type', 'avoir_vente')
            ->where('source_id', $avoir->id)
            ->first();

        if ($existant) {
            return $existant;
        }

        $compte = $this->resoudreCompte($avoir->entreprise_id, $modePaiement, $compteId);
        if (! $compte) {
            return null;
        }

        return $this->enregistrerMouvement([
            'entreprise_id'        => $avoir->entreprise_id,
            'compte_tresorerie_id' => $compte->id,
            'date_mouvement'       => ($avoir->created_at ?? now())->toDateString(),
            'sens'                 => 'sortie',
            'montant'              => (float) $avoir->montant_paye,
            'libelle'              => "Remboursement avoir {$avoir->numero}",
            'type_operation'       => 'vente',
            'source_type'          => 'avoir_vente',
            'source_id'            => $avoir->id,
            'reference'            => $avoir->numero,
            'user_id'              => $avoir->user_id,
        ]);
    }

    /**
     * Génère la sortie de trésorerie lors d'un paiement fournisseur (réception).
     */
    public function enregistrerPourPaiementReception(ReceptionFournisseur $reception, PaiementDetteFournisseur $paiement, ?int $compteId = null): ?MouvementTresorerie
    {
        if ($paiement->mode_paiement === 'credit' || (float) $paiement->montant <= 0) {
            return null;
        }

        $existant = MouvementTresorerie::where('entreprise_id', $reception->entreprise_id)
            ->where('source_type', 'paiement_fournisseur')
            ->where('source_id', $paiement->id)
            ->first();

        if ($existant) {
            return $existant;
        }

        $compte = $this->resoudreCompte($reception->entreprise_id, $paiement->mode_paiement, $compteId);
        if (! $compte) {
            return null;
        }

        $ref = $reception->reference_facture ?: "#{$reception->id}";

        return $this->enregistrerMouvement([
            'entreprise_id'        => $reception->entreprise_id,
            'compte_tresorerie_id' => $compte->id,
            'date_mouvement'       => ($paiement->date_paiement ?? $paiement->created_at ?? now())->toDateString(),
            'sens'                 => 'sortie',
            'montant'              => (float) $paiement->montant,
            'libelle'              => "Règlement fournisseur {$ref} ({$paiement->mode_paiement})",
            'type_operation'       => 'achat',
            'source_type'          => 'paiement_fournisseur',
            'source_id'            => $paiement->id,
            'reference'            => $reception->reference_facture,
            'user_id'              => $paiement->user_id ?? $reception->user_id,
        ]);
    }

    /**
     * Génère ou synchronise la sortie de trésorerie d'une dépense.
     */
    public function synchroniserPourDepense(Depense $depense, ?int $compteId = null): ?MouvementTresorerie
    {
        // Supprimer l'ancien mouvement auto si la dépense passe à annulée / brouillon / crédit
        if (in_array($depense->statut, ['annulee', 'brouillon'], true) || $depense->mode_paiement === 'credit' || (float) $depense->montant_ttc <= 0) {
            MouvementTresorerie::where('entreprise_id', $depense->entreprise_id)
                ->where('source_type', 'depense')
                ->where('source_id', $depense->id)
                ->delete();

            return null;
        }

        $compte = $this->resoudreCompte($depense->entreprise_id, $depense->mode_paiement, $compteId);
        if (! $compte) {
            return null;
        }

        $existant = MouvementTresorerie::where('entreprise_id', $depense->entreprise_id)
            ->where('source_type', 'depense')
            ->where('source_id', $depense->id)
            ->first();

        $attrs = [
            'compte_tresorerie_id' => $compte->id,
            'date_mouvement'       => $depense->date_depense?->toDateString() ?? now()->toDateString(),
            'sens'                 => 'sortie',
            'montant'              => round((float) $depense->montant_ttc, 2),
            'libelle'              => "Dépense {$depense->numero} — {$depense->libelle}",
            'type_operation'       => 'depense',
            'reference'            => $depense->numero,
        ];

        if ($existant) {
            $existant->update($attrs);

            return $existant->fresh();
        }

        return $this->enregistrerMouvement(array_merge($attrs, [
            'entreprise_id' => $depense->entreprise_id,
            'source_type'   => 'depense',
            'source_id'     => $depense->id,
            'user_id'       => $depense->user_id,
        ]));
    }

    /**
     * Enregistre le paiement d'une facture autonome uniquement (sans vente_id pour éviter double comptage).
     */
    public function enregistrerPourPaiementFacture(Facture $facture, PaiementFacture $paiement, ?int $compteId = null): ?MouvementTresorerie
    {
        if ($facture->vente_id !== null) {
            return null;
        }

        if ($paiement->mode_paiement === 'credit' || (float) $paiement->montant <= 0) {
            return null;
        }

        $existant = MouvementTresorerie::where('entreprise_id', $facture->entreprise_id)
            ->where('source_type', 'paiement_facture')
            ->where('source_id', $paiement->id)
            ->first();

        if ($existant) {
            return $existant;
        }

        $compte = $this->resoudreCompte($facture->entreprise_id, $paiement->mode_paiement, $compteId);
        if (! $compte) {
            return null;
        }

        return $this->enregistrerMouvement([
            'entreprise_id'        => $facture->entreprise_id,
            'compte_tresorerie_id' => $compte->id,
            'date_mouvement'       => now()->toDateString(),
            'sens'                 => 'entree',
            'montant'              => (float) $paiement->montant,
            'libelle'              => "Règlement facture {$facture->numero}",
            'type_operation'       => 'vente',
            'source_type'          => 'paiement_facture',
            'source_id'            => $paiement->id,
            'reference'            => $facture->numero,
            'user_id'              => $paiement->user_id ?? $facture->user_id,
        ]);
    }

    /**
     * Enregistre la sortie de trésorerie lors du paiement d'une déclaration de TVA.
     */
    public function enregistrerPourDeclarationTva(DeclarationTva $declaration, int $userId, ?int $compteId = null): ?MouvementTresorerie
    {
        if ((float) $declaration->tva_nette_a_payer <= 0) {
            return null;
        }

        $existant = MouvementTresorerie::where('entreprise_id', $declaration->entreprise_id)
            ->where('source_type', 'declaration_tva')
            ->where('source_id', $declaration->id)
            ->first();

        if ($existant) {
            return $existant;
        }

        $mode = $declaration->mode_paiement ?? 'virement';
        $compte = $this->resoudreCompte($declaration->entreprise_id, $mode, $compteId ?? $declaration->compte_tresorerie_id);
        if (! $compte) {
            return null;
        }

        return $this->enregistrerMouvement([
            'entreprise_id'        => $declaration->entreprise_id,
            'compte_tresorerie_id' => $compte->id,
            'date_mouvement'       => $declaration->date_paiement?->toDateString() ?? now()->toDateString(),
            'sens'                 => 'sortie',
            'montant'              => (float) $declaration->tva_nette_a_payer,
            'libelle'              => "Paiement TVA {$declaration->numero}",
            'type_operation'       => 'depense',
            'source_type'          => 'declaration_tva',
            'source_id'            => $declaration->id,
            'reference'            => $declaration->numero,
            'user_id'              => $userId,
        ]);
    }

    /**
     * Effectue un virement interne atomique entre deux comptes de la même entreprise.
     *
     * @return array{sortie: MouvementTresorerie, entree: MouvementTresorerie}
     */
    public function virementInterne(int $entrepriseId, int $userId, array $data): array
    {
        $sourceId = (int) $data['compte_source_id'];
        $destId   = (int) $data['compte_destination_id'];

        if ($sourceId === $destId) {
            throw ValidationException::withMessages([
                'compte_destination_id' => ['Les comptes source et destination doivent être différents.'],
            ]);
        }

        $source = CompteTresorerie::where('entreprise_id', $entrepriseId)->findOrFail($sourceId);
        $dest   = CompteTresorerie::where('entreprise_id', $entrepriseId)->findOrFail($destId);

        $montant = round((float) $data['montant'], 2);
        $date    = $data['date_mouvement'] ?? now()->toDateString();
        $libelle = $data['libelle'] ?? "Virement {$source->libelle} → {$dest->libelle}";

        return DB::transaction(function () use ($entrepriseId, $userId, $source, $dest, $montant, $date, $libelle, $data) {
            $sortie = MouvementTresorerie::create([
                'entreprise_id'         => $entrepriseId,
                'compte_tresorerie_id'  => $source->id,
                'compte_destination_id' => $dest->id,
                'date_mouvement'        => $date,
                'sens'                  => 'sortie',
                'montant'               => $montant,
                'libelle'               => $libelle,
                'type_operation'        => 'virement_interne',
                'source_type'           => 'virement_interne',
                'reference'             => $data['reference'] ?? null,
                'notes'                 => $data['notes'] ?? null,
                'user_id'               => $userId,
            ]);

            $entree = MouvementTresorerie::create([
                'entreprise_id'         => $entrepriseId,
                'compte_tresorerie_id'  => $dest->id,
                'compte_destination_id' => $source->id,
                'date_mouvement'        => $date,
                'sens'                  => 'entree',
                'montant'               => $montant,
                'libelle'               => $libelle,
                'type_operation'        => 'virement_interne',
                'source_type'           => 'virement_interne',
                'source_id'             => $sortie->id,
                'reference'             => $data['reference'] ?? null,
                'notes'                 => $data['notes'] ?? null,
                'user_id'               => $userId,
            ]);

            $sortie->update(['source_id' => $entree->id]);

            return [
                'sortie' => $sortie->fresh(['compte', 'compteDestination']),
                'entree' => $entree->fresh(['compte', 'compteDestination']),
            ];
        });
    }
}
