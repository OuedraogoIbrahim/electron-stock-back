<?php

namespace App\Services;

use App\Models\CompteTresorerie;
use App\Models\Configuration;
use App\Models\ReceptionFournisseur;
use App\Models\RetourFournisseur;
use App\Models\UtilisationAvoirFournisseur;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RetourFournisseurService
{
    use Auditable;

    public function __construct(
        private readonly MouvementStockService $stock,
        private readonly NumerotationService $numerotation,
        private readonly TresorerieService $tresorerie,
    ) {}

    public function enregistrer(int $entrepriseId, int $userId, int $receptionId, array $donnees): RetourFournisseur
    {
        return DB::transaction(function () use ($entrepriseId, $userId, $receptionId, $donnees) {
            $reception = ReceptionFournisseur::where('entreprise_id', $entrepriseId)->lockForUpdate()->findOrFail($receptionId);
            $dejaCree = $reception->retours()->where('id_local', $donnees['id_local'])->first();
            if ($dejaCree) {
                return $dejaCree;
            }

            if ($donnees['date_avoir'] < $reception->created_at->toDateString()) {
                throw ValidationException::withMessages(['date_avoir' => 'L’avoir doit être daté de la réception ou d’une date ultérieure.']);
            }
            $lignes = $reception->lignes()->whereIn('id', array_column($donnees['lignes'], 'ligne_reception_fournisseur_id'))
                ->withSum('lignesRetour as quantite_retournee', 'quantite')
                ->orderBy('produit_id')->orderBy('variante_id')->orderBy('id')->get();
            $quantites = array_column($donnees['lignes'], 'quantite', 'ligne_reception_fournisseur_id');
            if ($lignes->count() !== count($quantites)) {
                throw ValidationException::withMessages(['lignes' => 'Chaque article retourné doit appartenir à la réception d’origine.']);
            }
            foreach ($lignes as $ligne) {
                if ($quantites[$ligne->id] > $ligne->quantite - (int) $ligne->quantite_retournee) {
                    throw ValidationException::withMessages(['lignes' => 'La quantité saisie dépasse la quantité reçue et encore retournable.']);
                }
            }

            $ht = self::centimes($donnees['montant_ht']);
            $taxe = self::centimes($donnees['tva_montant']);
            $ttc = $ht + $taxe;
            $origineTtc = self::centimes($reception->montant_total);
            $origineTaxe = self::centimes($reception->tva_montant);
            $precedents = $reception->retours()
                ->selectRaw('COALESCE(SUM(montant_ht), 0) AS ht, COALESCE(SUM(tva_montant), 0) AS tva')->first();
            if ($ttc <= 0 || $ht + self::centimes($precedents->ht) > $origineTtc - $origineTaxe
                || $taxe + self::centimes($precedents->tva) > $origineTaxe) {
                throw ValidationException::withMessages(['montant_ht' => 'Le montant de l’avoir doit être positif et les avoirs cumulés doivent rester dans les limites HT et TVA de la réception.']);
            }

            $impute = min(self::centimes($reception->montant_restant), $ttc);
            $retour = $reception->retours()->create([
                'entreprise_id' => $entrepriseId,
                'user_id' => $userId,
                'id_local' => $donnees['id_local'],
                'numero' => $this->numerotation->suivant($entrepriseId, 'retour_fournisseur'),
                'date_avoir' => $donnees['date_avoir'],
                'reference_avoir' => $donnees['reference_avoir'] ?? null,
                'motif' => $donnees['motif'],
                'montant_ht' => $ht / 100,
                'tva_montant' => $taxe / 100,
                'montant_ttc' => $ttc / 100,
                'montant_impute' => $impute / 100,
            ]);

            foreach ($lignes as $ligne) {
                $quantite = (int) $quantites[$ligne->id];
                $retour->lignes()->create(['ligne_reception_fournisseur_id' => $ligne->id, 'quantite' => $quantite]);
                $this->stock->appliquer([
                    'entreprise_id' => $entrepriseId, 'user_id' => $userId,
                    'produit_id' => $ligne->produit_id, 'variante_id' => $ligne->variante_id,
                    'entrepot_id' => $reception->entrepot_id, 'type' => 'sortie', 'quantite' => $quantite,
                    'exiger_stock_disponible' => true,
                    'motif' => "Retour fournisseur {$retour->numero}",
                    'source_type' => 'retour_fournisseur', 'source_id' => $retour->id,
                ]);
            }

            $reception->mettreAJourReglement([
                'montant_avoirs_imputes' => (self::centimes($reception->montant_avoirs_imputes) + $impute) / 100,
            ]);
            self::logSuccess('create', 'RetourFournisseur', $retour->id, null, $retour->toArray(), $entrepriseId);

            return $retour;
        }, 3);
    }

    public function utiliserCredit(int $entrepriseId, int $userId, int $retourId, array $donnees): UtilisationAvoirFournisseur
    {
        return DB::transaction(function () use ($entrepriseId, $userId, $retourId, $donnees) {
            $retour = RetourFournisseur::where('entreprise_id', $entrepriseId)->lockForUpdate()->findOrFail($retourId);
            $montant = self::centimes($donnees['montant']);
            $receptionId = isset($donnees['reception_fournisseur_id']) ? (int) $donnees['reception_fournisseur_id'] : null;
            $compteId = isset($donnees['compte_tresorerie_id']) ? (int) $donnees['compte_tresorerie_id'] : null;
            $reference = $donnees['reference'] ?? null;
            $dejaCree = $retour->utilisations()->where('id_local', $donnees['id_local'])->first();
            if ($dejaCree) {
                abort_unless($dejaCree->type === $donnees['type'] && $dejaCree->reception_fournisseur_id === $receptionId
                    && $dejaCree->compte_tresorerie_id === $compteId && self::centimes($dejaCree->montant) === $montant
                    && $dejaCree->date_operation->toDateString() === $donnees['date_operation'] && $dejaCree->reference === $reference,
                    409, 'Cette demande a déjà enregistré une autre utilisation. Consultez l’historique avant de continuer.');

                return $dejaCree;
            }

            if ($donnees['date_operation'] < $retour->date_avoir->toDateString()) {
                throw ValidationException::withMessages(['date_operation' => 'La date de l’opération doit être égale ou postérieure à celle de l’avoir.']);
            }
            if ($montant > self::centimes($retour->credit_disponible)) {
                throw ValidationException::withMessages(['montant' => 'Le montant dépasse le crédit encore disponible.']);
            }

            $reception = null;
            if ($donnees['type'] === 'imputation') {
                $reception = $retour->autresReceptionsDuFournisseur()->lockForUpdate()->find($receptionId);
                if (! $reception) {
                    throw ValidationException::withMessages(['reception_fournisseur_id' => 'Choisissez une autre réception du même fournisseur.']);
                }
                if ($donnees['date_operation'] < $reception->created_at->toDateString()) {
                    throw ValidationException::withMessages(['date_operation' => 'L’imputation doit être datée de la réception à solder ou d’une date ultérieure.']);
                }
                if ($montant > self::centimes($reception->montant_restant)) {
                    throw ValidationException::withMessages(['montant' => 'Le montant dépasse le reste à payer sur la réception choisie.']);
                }
            } else {
                $compte = $this->comptesRemboursement($entrepriseId)->lockForUpdate()->find($compteId);
                if (! $compte) {
                    throw ValidationException::withMessages(['compte_tresorerie_id' => 'Choisissez un compte actif de l’entreprise dans la devise de l’avoir.']);
                }
            }

            $utilisation = $retour->utilisations()->create([
                'id_local' => $donnees['id_local'], 'type' => $donnees['type'], 'user_id' => $userId,
                'reception_fournisseur_id' => $receptionId, 'compte_tresorerie_id' => $compteId,
                'date_operation' => $donnees['date_operation'], 'montant' => $montant / 100, 'reference' => $reference,
            ]);

            if ($reception) {
                $reception->mettreAJourReglement([
                    'montant_avoirs_imputes' => (self::centimes($reception->montant_avoirs_imputes) + $montant) / 100,
                ]);
            } else {
                $this->tresorerie->enregistrerMouvement([
                    'entreprise_id' => $entrepriseId, 'user_id' => $userId, 'compte_tresorerie_id' => $compteId,
                    'date_mouvement' => $donnees['date_operation'], 'sens' => 'entree', 'montant' => $montant / 100,
                    'libelle' => "Remboursement de l’avoir fournisseur {$retour->numero}", 'type_operation' => 'achat',
                    'source_type' => UtilisationAvoirFournisseur::SOURCE_REMBOURSEMENT, 'source_id' => $utilisation->id,
                    'reference' => $reference,
                ]);
            }
            self::logSuccess('create', 'UtilisationAvoirFournisseur', $utilisation->id, null, $utilisation->toArray(), $entrepriseId);

            return $utilisation;
        }, 3);
    }

    public function comptesRemboursement(int $entrepriseId): Builder
    {
        $devise = Configuration::where('entreprise_id', $entrepriseId)->value('devise_defaut') ?? 'XOF';

        return CompteTresorerie::where('entreprise_id', $entrepriseId)->where('actif', true)->where('devise', $devise);
    }

    private static function centimes(mixed $montant): int
    {
        return (int) round((float) $montant * 100);
    }
}
