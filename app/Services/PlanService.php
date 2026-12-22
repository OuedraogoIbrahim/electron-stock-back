<?php

namespace App\Services;

use App\Models\Licence;
use App\Models\ParametrePlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Source de vérité des plans d'abonnement : normalisation des anciennes
 * formules, fonctionnalités autorisées, limites et quota fair-use de l'IA.
 */
class PlanService
{
    /** @var array<string, array<string, mixed>>|null */
    private ?array $parametresCache = null;

    public function normaliser(?string $plan): string
    {
        $nettoye = strtolower(trim((string) $plan));
        $aliases = (array) config('plans.aliases', []);

        if (isset($aliases[$nettoye])) {
            $nettoye = (string) $aliases[$nettoye];
        }

        $plans = (array) config('plans.plans', []);

        return isset($plans[$nettoye])
            ? $nettoye
            : (string) config('plans.defaut', 'pro');
    }

    public function planPourEntreprise(int $entrepriseId): string
    {
        return $this->normaliser(
            Licence::where('entreprise_id', $entrepriseId)->value('plan')
        );
    }

    public function definition(string $plan): array
    {
        $normalise = $this->normaliser($plan);
        $base = (array) (config("plans.plans.{$normalise}") ?? config('plans.plans.pro', []));
        $parametres = $this->lignesParametres()[$normalise] ?? null;

        if ($parametres !== null) {
            $base['limites'] = $parametres['limites'];
            $base['prix'] = $parametres['prix'];
            $base['essai_jours'] = $parametres['essai_jours'];
        }

        return $base;
    }

    public function libelle(string $plan): string
    {
        $normalise = $this->normaliser($plan);

        return (string) (config("plans.libelles.{$normalise}") ?? ucfirst($normalise));
    }

    public function fonctionnalites(string $plan): array
    {
        $definition = $this->definition($plan);
        $resultat = [];

        foreach ((array) config('plans.fonctionnalites', []) as $fonctionnalite) {
            $resultat[$fonctionnalite] = (bool) ($definition['fonctionnalites'][$fonctionnalite] ?? false);
        }

        return $resultat;
    }

    public function limites(string $plan): array
    {
        $limites = (array) ($this->definition($plan)['limites'] ?? []);

        return [
            'entrepots' => isset($limites['entrepots']) ? (int) $limites['entrepots'] : null,
            'utilisateurs' => isset($limites['utilisateurs']) ? (int) $limites['utilisateurs'] : null,
            'messages_ia_mois' => isset($limites['messages_ia_mois']) ? (int) $limites['messages_ia_mois'] : null,
        ];
    }

    public function prix(string $plan): array
    {
        $prix = (array) ($this->definition($plan)['prix'] ?? []);

        return [
            '1_mois' => isset($prix['1_mois']) ? (int) $prix['1_mois'] : null,
            '6_mois' => isset($prix['6_mois']) ? (int) $prix['6_mois'] : null,
            '12_mois' => isset($prix['12_mois']) ? (int) $prix['12_mois'] : null,
        ];
    }

    /**
     * Durée de l'essai gratuit, configurable par le superadmin (14 jours par
     * défaut). Le repli sur la configuration permet de fonctionner avant la
     * migration de la table `parametres_plans`.
     */
    public function essaiJours(): int
    {
        $parametres = $this->lignesParametres()['essai'] ?? null;
        $jours = $parametres['essai_jours'] ?? config('licence.essai_jours', 14);

        return max(1, (int) $jours);
    }

    /**
     * Configuration complète des plans destinée aux clients (tarifs, limites,
     * fonctionnalités et durée d'essai).
     */
    public function plansPublics(): array
    {
        $resultat = [];

        foreach (array_keys((array) config('plans.plans', [])) as $plan) {
            $resultat[$plan] = [
                'id' => $plan,
                'libelle' => $this->libelle($plan),
                'fonctionnalites' => $this->fonctionnalites($plan),
                'limites' => $this->limites($plan),
                'prix' => $this->prix($plan),
                'essai_jours' => $plan === 'essai' ? $this->essaiJours() : null,
            ];
        }

        return $resultat;
    }

    /**
     * Met à jour les tarifs et limites d'un plan depuis la console superadmin.
     */
    public function mettreAJourPlan(string $plan, array $donnees): array
    {
        $normalise = $this->normaliser($plan);
        $parametre = ParametrePlan::firstOrNew(['plan' => $normalise]);

        if (! $parametre->exists) {
            $prix = $this->prix($normalise);
            $limites = $this->limites($normalise);

            $parametre->fill([
                'prix_1_mois' => $prix['1_mois'],
                'prix_6_mois' => $prix['6_mois'],
                'prix_12_mois' => $prix['12_mois'],
                'entrepots' => $limites['entrepots'],
                'utilisateurs' => $limites['utilisateurs'],
                'messages_ia_mois' => $limites['messages_ia_mois'],
                'essai_jours' => $normalise === 'essai' ? $this->essaiJours() : null,
            ]);
        }

        $champs = [
            'prix_1_mois',
            'prix_6_mois',
            'prix_12_mois',
            'entrepots',
            'utilisateurs',
            'messages_ia_mois',
            'essai_jours',
        ];

        foreach ($champs as $champ) {
            if (array_key_exists($champ, $donnees)) {
                $parametre->{$champ} = $donnees[$champ];
            }
        }

        $parametre->save();
        $this->parametresCache = null;

        return $this->plansPublics()[$normalise];
    }

    public function aFonctionnalite(int $entrepriseId, string $fonctionnalite): bool
    {
        $plan = $this->planPourEntreprise($entrepriseId);

        return (bool) ($this->fonctionnalites($plan)[$fonctionnalite] ?? false);
    }

    public function limite(string $plan, string $ressource): ?int
    {
        $limites = $this->limites($plan);

        if (! array_key_exists($ressource, $limites) || $limites[$ressource] === null) {
            return null;
        }

        return (int) $limites[$ressource];
    }

    public function erreurLimite(string $plan, string $ressource, int $limite, int $actuel): array
    {
        $libelles = [
            'entrepots' => ['entrepôt actif', 'entrepôts actifs'],
            'utilisateurs' => ['utilisateur actif', 'utilisateurs actifs'],
            'messages_ia_mois' => ['message IA ce mois', 'messages IA ce mois'],
        ];

        [$singulier, $pluriel] = $libelles[$ressource] ?? [$ressource, $ressource];
        $nom = $limite > 1 ? $pluriel : $singulier;

        return [
            'message' => sprintf(
                'Limite du plan %s atteinte : %d %s maximum.',
                $this->libelle($plan),
                $limite,
                $nom,
            ),
            'error' => 'PLAN_LIMIT_REACHED',
            'ressource' => $ressource,
            'limite' => $limite,
            'actuel' => $actuel,
            'plan_actuel' => $plan,
            'plan_requis' => 'business',
        ];
    }

    /**
     * Retourne le payload d'erreur si l'ajout dépasserait la limite du plan.
     */
    public function controlerLimite(
        int $entrepriseId,
        string $ressource,
        int $actuel,
        int $supplement = 1,
    ): ?array {
        $plan = $this->planPourEntreprise($entrepriseId);
        $limite = $this->limite($plan, $ressource);

        if ($limite === null || ($actuel + $supplement) <= $limite) {
            return null;
        }

        return $this->erreurLimite($plan, $ressource, $limite, $actuel);
    }

    /**
     * Consomme un message IA pour l'entreprise. Retourne un payload 403 si le
     * quota mensuel fair-use est atteint, sinon null.
     */
    public function consommerMessageIa(int $entrepriseId): ?array
    {
        return DB::transaction(function () use ($entrepriseId) {
            $plan = $this->planPourEntreprise($entrepriseId);
            $limite = $this->limite($plan, 'messages_ia_mois');
            $periode = now()->format('Y-m');

            $ligne = DB::table('ai_usages')
                ->where('entreprise_id', $entrepriseId)
                ->where('periode', $periode)
                ->lockForUpdate()
                ->first();

            $utilises = (int) ($ligne->messages ?? 0);

            if ($limite !== null && $utilises >= $limite) {
                return [
                    'message' => sprintf(
                        'Quota IA atteint ce mois-ci : %d messages maximum (fair-use du plan %s).',
                        $limite,
                        $this->libelle($plan),
                    ),
                    'error' => 'PLAN_AI_QUOTA_REACHED',
                    'limite' => $limite,
                    'utilises' => $utilises,
                    'periode' => $periode,
                    'plan_actuel' => $plan,
                    'plan_requis' => 'business',
                ];
            }

            if ($ligne) {
                DB::table('ai_usages')->where('id', $ligne->id)->increment('messages');
            } else {
                DB::table('ai_usages')->insert([
                    'entreprise_id' => $entrepriseId,
                    'periode' => $periode,
                    'messages' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return null;
        });
    }

    /**
     * Charge les paramètres configurés en base, avec les valeurs de
     * configuration comme valeurs par défaut. Tolère l'absence de la table
     * (avant migration) et les erreurs de connexion.
     */
    private function lignesParametres(): array
    {
        if ($this->parametresCache !== null) {
            return $this->parametresCache;
        }

        $lignes = [];

        foreach ((array) config('plans.plans', []) as $plan => $definition) {
            $prixConfig = (array) config("plans.prix.{$plan}", []);

            $lignes[$plan] = [
                'plan' => $plan,
                'prix' => [
                    '1_mois' => isset($prixConfig['1_mois']) ? (int) $prixConfig['1_mois'] : null,
                    '6_mois' => isset($prixConfig['6_mois']) ? (int) $prixConfig['6_mois'] : null,
                    '12_mois' => isset($prixConfig['12_mois']) ? (int) $prixConfig['12_mois'] : null,
                ],
                'limites' => [
                    'entrepots' => isset($definition['limites']['entrepots'])
                        ? (int) $definition['limites']['entrepots']
                        : null,
                    'utilisateurs' => isset($definition['limites']['utilisateurs'])
                        ? (int) $definition['limites']['utilisateurs']
                        : null,
                    'messages_ia_mois' => isset($definition['limites']['messages_ia_mois'])
                        ? (int) $definition['limites']['messages_ia_mois']
                        : null,
                ],
                'essai_jours' => $plan === 'essai'
                    ? max(1, (int) config('licence.essai_jours', 14))
                    : null,
            ];
        }

        try {
            if (! Schema::hasTable('parametres_plans')) {
                return $this->parametresCache = $lignes;
            }

            foreach (ParametrePlan::query()->get() as $parametre) {
                $plan = (string) $parametre->plan;
                if (! isset($lignes[$plan])) {
                    continue;
                }

                $lignes[$plan]['prix'] = [
                    '1_mois' => $parametre->prix_1_mois !== null ? (int) $parametre->prix_1_mois : null,
                    '6_mois' => $parametre->prix_6_mois !== null ? (int) $parametre->prix_6_mois : null,
                    '12_mois' => $parametre->prix_12_mois !== null ? (int) $parametre->prix_12_mois : null,
                ];
                $lignes[$plan]['limites'] = [
                    'entrepots' => $parametre->entrepots !== null ? (int) $parametre->entrepots : null,
                    'utilisateurs' => $parametre->utilisateurs !== null ? (int) $parametre->utilisateurs : null,
                    'messages_ia_mois' => $parametre->messages_ia_mois !== null ? (int) $parametre->messages_ia_mois : null,
                ];

                if ($plan === 'essai' && $parametre->essai_jours !== null) {
                    $lignes[$plan]['essai_jours'] = max(1, (int) $parametre->essai_jours);
                }
            }
        } catch (\Throwable) {
            // La configuration statique reste le repli en cas d'indisponibilité.
        }

        return $this->parametresCache = $lignes;
    }
}
