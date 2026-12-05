<?php

namespace App\Services;

use App\Models\Configuration;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Numérotation séquentielle et sans trou des documents commerciaux.
 *
 * Le numéro est réservé sur une ligne de compteur verrouillée
 * (`compteurs_documents`) et non plus déduit d'un `max(numero)`, ce qui
 * élimine les doublons en accès concurrent.
 *
 * `suivant()` doit être appelé DANS la transaction qui persiste le document :
 * le verrou tient jusqu'au commit, et un rollback annule la réservation —
 * d'où une séquence sans trou.
 */
class NumerotationService
{
    /**
     * Format par type de document. Les formats reproduisent ceux déjà en base
     * afin de ne pas créer de rupture dans l'historique :
     *   vente / avoir  → PREFIXE-AAAA-000001   (annuel, 6 chiffres)
     *   facture / devis → PREFIXE-AAAAMM-0001  (mensuel, 4 chiffres)
     */
    private const FORMATS = [
        'vente' => [
            'table' => 'ventes',
            'config' => 'prefixe_numero_vente',
            'defaut' => 'VTE',
            'periode' => 'Y',
            'padding' => 6,
        ],
        'avoir' => [
            'table' => 'ventes',
            'config' => 'prefixe_numero_vente',
            'defaut' => 'VTE',
            'suffixe' => 'AV',
            'periode' => 'Y',
            'padding' => 6,
        ],
        'facture' => [
            'table' => 'factures',
            'config' => 'prefixe_numero_facture',
            'defaut' => 'FAC',
            'periode' => 'Ym',
            'padding' => 4,
        ],
        'devis' => [
            'table' => 'devis',
            'config' => 'prefixe_numero_devis',
            'defaut' => 'DEV',
            'periode' => 'Ym',
            'padding' => 4,
        ],
        'depense' => [
            'table' => 'depenses',
            'config' => null,
            'defaut' => 'DEP',
            'periode' => 'Ym',
            'padding' => 4,
        ],
        'declaration_tva' => [
            'table' => 'declarations_tva',
            'config' => null,
            'defaut' => 'TVA',
            'periode' => 'Ym',
            'padding' => 4,
        ],
        'retour_fournisseur' => [
            'table' => 'retours_fournisseur',
            'config' => null,
            'defaut' => 'RFO',
            'periode' => 'Ym',
            'padding' => 4,
        ],
        'immobilisation' => [
            'table' => 'immobilisations',
            'config' => null,
            'defaut' => 'IMM',
            'periode' => 'Y',
            'padding' => 6,
        ],
    ];

    /**
     * Réserve et retourne le prochain numéro. À appeler dans une transaction.
     */
    public function suivant(int $entrepriseId, string $type): string
    {
        $format = $this->format($type);
        $prefixe = $this->prefixe($entrepriseId, $format);
        $periode = date($format['periode']);

        $attributs = [
            'entreprise_id' => $entrepriseId,
            'type' => $type,
            'prefixe' => $prefixe,
            'periode' => $periode,
        ];

        $this->initialiserCompteur($attributs, $format);

        $compteur = DB::table('compteurs_documents')
            ->where($attributs)
            ->lockForUpdate()
            ->first();

        $sequentiel = (int) $compteur->dernier_numero + 1;
        $numero = $this->formater($prefixe, $periode, $sequentiel, $format['padding']);

        // Filet : le compteur peut avoir dérivé sous la table (restauration de
        // sauvegarde partielle, insertion manuelle, ou compteur créé avant que
        // l'unicité soit cloisonnée par entreprise). Se recaler coûte une lecture
        // indexée ; ne pas le faire coûte une 1062 au milieu de la transaction du
        // document, donc une vente perdue et un item de file bloqué.
        if ($this->numeroExiste($entrepriseId, $format, $numero)) {
            $sequentiel = max(
                $sequentiel,
                $this->dernierSequentielExistant($entrepriseId, $prefixe, $periode, $format) + 1
            );
            $numero = $this->formater($prefixe, $periode, $sequentiel, $format['padding']);
        }

        DB::table('compteurs_documents')
            ->where('id', $compteur->id)
            ->update([
                'dernier_numero' => $sequentiel,
                'updated_at' => now(),
            ]);

        return $numero;
    }

    /**
     * Prochain numéro probable, sans réservation ni verrou.
     * Réservé à l'affichage : le numéro définitif vient de `suivant()`.
     */
    public function apercu(int $entrepriseId, string $type): string
    {
        $format = $this->format($type);
        $prefixe = $this->prefixe($entrepriseId, $format);
        $periode = date($format['periode']);

        $dernier = DB::table('compteurs_documents')
            ->where([
                'entreprise_id' => $entrepriseId,
                'type' => $type,
                'prefixe' => $prefixe,
                'periode' => $periode,
            ])
            ->value('dernier_numero');

        $dernier ??= $this->dernierSequentielExistant($entrepriseId, $prefixe, $periode, $format);

        return $this->formater($prefixe, $periode, (int) $dernier + 1, $format['padding']);
    }

    /**
     * Crée la ligne de compteur si absente, amorcée sur les documents déjà en
     * base pour ne pas réattribuer un numéro existant.
     *
     * `insertOrIgnore` est portable (MySQL / PostgreSQL / SQLite) et ne lève pas
     * d'exception en cas de course, donc n'invalide pas la transaction appelante
     * sous PostgreSQL.
     */
    private function initialiserCompteur(array $attributs, array $format): void
    {
        if (DB::table('compteurs_documents')->where($attributs)->exists()) {
            return;
        }

        $amorce = $this->dernierSequentielExistant(
            $attributs['entreprise_id'],
            $attributs['prefixe'],
            $attributs['periode'],
            $format
        );

        DB::table('compteurs_documents')->insertOrIgnore($attributs + [
            'dernier_numero' => $amorce,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Plus grand séquentiel déjà attribué pour ce préfixe et cette période.
     *
     * Seuls les numéros conformes au format sont pris en compte : les numéros
     * historiques malformés (ex. suffixe aléatoire des ventes avant correction)
     * sont ignorés. Ils restent uniques car strictement plus longs.
     */
    private function dernierSequentielExistant(int $entrepriseId, string $prefixe, string $periode, array $format): int
    {
        $numeros = DB::table($format['table'])
            ->where('entreprise_id', $entrepriseId)
            ->where('numero', 'like', "{$prefixe}-{$periode}-%")
            ->pluck('numero');

        $attendu = strlen("{$prefixe}-{$periode}-") + $format['padding'];
        $max = 0;

        foreach ($numeros as $numero) {
            if (strlen($numero) !== $attendu) {
                continue;
            }

            $sequentiel = substr($numero, -$format['padding']);

            if (ctype_digit($sequentiel)) {
                $max = max($max, (int) $sequentiel);
            }
        }

        return $max;
    }

    /**
     * Ce numéro est-il déjà porté par un document de cette entreprise ?
     * Lecture indexée par `<table>_entreprise_numero_unique`.
     */
    private function numeroExiste(int $entrepriseId, array $format, string $numero): bool
    {
        return DB::table($format['table'])
            ->where('entreprise_id', $entrepriseId)
            ->where('numero', $numero)
            ->exists();
    }

    private function prefixe(int $entrepriseId, array $format): string
    {
        $prefixe = ! empty($format['config'])
            ? Configuration::where('entreprise_id', $entrepriseId)->value($format['config'])
            : null;

        $prefixe = $prefixe ?: $format['defaut'];

        return isset($format['suffixe'])
            ? "{$prefixe}-{$format['suffixe']}"
            : $prefixe;
    }

    private function formater(string $prefixe, string $periode, int $sequentiel, int $padding): string
    {
        return sprintf("%s-%s-%0{$padding}d", $prefixe, $periode, $sequentiel);
    }

    private function format(string $type): array
    {
        if (! isset(self::FORMATS[$type])) {
            throw new InvalidArgumentException("Type de document inconnu pour la numérotation : {$type}");
        }

        return self::FORMATS[$type];
    }
}
