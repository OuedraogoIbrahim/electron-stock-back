<?php

namespace App\Services;

use App\Models\ActivationLicence;
use App\Models\Entreprise;
use App\Models\Licence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Règles métier de licence : création/renouvellement/révocation, signature
 * Ed25519 des jetons de vérification et journalisation des activations.
 */
class LicenceService
{
    public function __construct(private readonly PlanService $plans)
    {
    }

    public function trouver(int $entrepriseId): ?Licence
    {
        return Licence::where('entreprise_id', $entrepriseId)->first();
    }

    public function referencePour(int $entrepriseId): string
    {
        return sprintf('LIC-%s-%05d', now()->format('Y'), $entrepriseId);
    }

    /**
     * Crée l'essai automatique d'une nouvelle entreprise.
     */
    public function creerEssai(Entreprise $entreprise): Licence
    {
        $existante = $this->trouver($entreprise->id);
        if ($existante) {
            return $existante;
        }

        $maintenant = now();

        return Licence::create([
            'entreprise_id' => $entreprise->id,
            'reference' => $this->referencePour($entreprise->id),
            'plan' => 'essai',
            'date_debut' => $maintenant,
            'date_expiration' => $maintenant->copy()->addDays($this->plans->essaiJours()),
            'statut' => Licence::STATUT_ACTIVE,
        ]);
    }

    /**
     * Crée ou renouvelle la licence d'une entreprise avec une nouvelle date
     * d'expiration. Une licence révoquée/expirée redevient active.
     */
    public function definir(Entreprise $entreprise, Carbon $dateExpiration, ?string $plan = null): Licence
    {
        return DB::transaction(function () use ($entreprise, $dateExpiration, $plan) {
            $licence = $this->trouver($entreprise->id);
            $maintenant = now();

            if (! $licence) {
                return Licence::create([
                    'entreprise_id' => $entreprise->id,
                    'reference' => $this->referencePour($entreprise->id),
                    'plan' => $this->plans->normaliser($plan ?: 'pro'),
                    'date_debut' => $maintenant,
                    'date_expiration' => $dateExpiration,
                    'statut' => Licence::STATUT_ACTIVE,
                ]);
            }

            $etaitActive = $licence->statutEffectif() === 'active';

            $licence->update([
                'plan' => $plan !== null ? $this->plans->normaliser($plan) : $licence->plan,
                'date_debut' => $etaitActive ? $licence->date_debut : $maintenant,
                'date_expiration' => $dateExpiration,
                'statut' => Licence::STATUT_ACTIVE,
                'revoquee_at' => null,
                'motif_revocation' => null,
            ]);

            return $licence->fresh();
        });
    }

    public function revoquer(Licence $licence, ?string $motif = null): Licence
    {
        $licence->update([
            'statut' => Licence::STATUT_REVOQUEE,
            'revoquee_at' => now(),
            'motif_revocation' => $motif,
        ]);

        return $licence->fresh();
    }

    /**
     * Enregistre une vérification (heure serveur + poste) et retourne l'état
     * signé destiné au cache local Electron.
     */
    public function verifier(int $entrepriseId, ?string $machineId = null, ?string $nomMachine = null, ?string $versionApp = null): array
    {
        $maintenant = now();
        $licence = $this->trouver($entrepriseId);

        if ($licence) {
            $licence->forceFill(['derniere_verification_at' => $maintenant])->save();

            if ($machineId) {
                $activation = ActivationLicence::firstOrNew([
                    'entreprise_id' => $entrepriseId,
                    'machine_id' => $machineId,
                ]);
                $activation->nom_machine = $nomMachine;
                $activation->version_app = $versionApp;
                $activation->derniere_connexion_at = $maintenant;
                $activation->save();
            }
        }

        $payload = $this->construirePayload($entrepriseId, $maintenant);
        $jeton = $this->signer($payload);

        return [
            'licence' => $payload,
            'jeton' => $jeton,
            'server_time' => $maintenant->toIso8601String(),
            'verification_max_heures' => (int) config('licence.verification_max_heures', 48),
            'avertissement_jours' => (int) config('licence.avertissement_jours', 7),
        ];
    }

    /**
     * Payload public de licence (sans données sensibles).
     */
    public function construirePayload(int $entrepriseId, ?Carbon $maintenant = null): array
    {
        $maintenant ??= now();
        $licence = $this->trouver($entrepriseId);

        if (! $licence) {
            return [
                'v' => 1,
                'entreprise_id' => $entrepriseId,
                'reference' => null,
                'plan' => null,
                'fonctionnalites' => array_fill_keys((array) config('plans.fonctionnalites', []), false),
                'limites' => [
                    'entrepots' => 0,
                    'utilisateurs' => 0,
                    'messages_ia_mois' => 0,
                ],
                'date_debut' => null,
                'date_expiration' => null,
                'statut' => 'absente',
                'valide' => false,
                'jours_restants' => 0,
                'verifie_le' => $maintenant->toIso8601String(),
            ];
        }

        $statut = $licence->statutEffectif();
        $plan = $this->plans->normaliser($licence->plan);

        return [
            'v' => 1,
            'entreprise_id' => $entrepriseId,
            'reference' => $licence->reference,
            'plan' => $plan,
            'fonctionnalites' => $this->plans->fonctionnalites($plan),
            'limites' => $this->plans->limites($plan),
            'date_debut' => $licence->date_debut?->toIso8601String(),
            'date_expiration' => $licence->date_expiration?->toIso8601String(),
            'statut' => $statut,
            'valide' => $statut === 'active',
            'jours_restants' => $licence->joursRestants(),
            'verifie_le' => $maintenant->toIso8601String(),
        ];
    }

    /**
     * Signe le payload en Ed25519. Format : `v1.<payload_base64url>.<signature_base64url>`.
     */
    public function signer(array $payload): string
    {
        $privee = $this->clePrivee();
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('Impossible de sérialiser le payload de licence.');
        }

        $payloadB64 = self::base64Url($json);
        $signature = sodium_crypto_sign_detached($payloadB64, $privee);

        return 'v1.' . $payloadB64 . '.' . self::base64Url($signature);
    }

    /**
     * Vérifie un jeton signé (utile pour les tests et le diagnostic).
     */
    public function verifierJeton(string $jeton): ?array
    {
        $parties = explode('.', $jeton);
        if (count($parties) !== 3 || $parties[0] !== 'v1') {
            return null;
        }

        $publique = $this->clePublique();
        if (! $publique) {
            return null;
        }

        $payloadB64 = $parties[1];
        $signature = self::base64UrlDecode($parties[2]);
        $valide = sodium_crypto_sign_verify_detached($signature, $payloadB64, $publique);
        if (! $valide) {
            return null;
        }

        $payload = json_decode(self::base64UrlDecode($payloadB64), true);

        return is_array($payload) ? $payload : null;
    }

    private function clePrivee(): string
    {
        $b64 = (string) config('licence.private_key');
        $brute = $b64 !== '' ? base64_decode($b64, true) : false;

        if ($brute === false || strlen($brute) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException(
                'Clé privée de licence absente ou invalide (LICENCE_PRIVATE_KEY). '
                . 'Générez-la avec : php -r "echo base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));"'
            );
        }

        return $brute;
    }

    private function clePublique(): ?string
    {
        $b64 = (string) config('licence.public_key');
        $brute = $b64 !== '' ? base64_decode($b64, true) : false;

        if ($brute === false || strlen($brute) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }

        return $brute;
    }

    public static function base64Url(string $donnees): string
    {
        return rtrim(strtr(base64_encode($donnees), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $texte): string
    {
        $reste = strlen($texte) % 4;
        if ($reste > 0) {
            $texte .= str_repeat('=', 4 - $reste);
        }

        return base64_decode(strtr($texte, '-_', '+/')) ?: '';
    }
}
