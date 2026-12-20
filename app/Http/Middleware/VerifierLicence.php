<?php

namespace App\Http\Middleware;

use App\Services\LicenceService;
use Closure;
use Illuminate\Http\Request;

/**
 * Bloque les opérations métier lorsque la licence de l'entreprise n'est plus
 * valide (absente, expirée ou révoquée).
 *
 * Le contrôle est fait côté serveur : même si le binaire Electron est modifié,
 * les données restent protégées. Les routes de connexion, de profil minimal et
 * de consultation de licence restent accessibles pour afficher proprement
 * l'écran de blocage.
 */
class VerifierLicence
{
    public function __construct(private readonly LicenceService $licences)
    {
    }

    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        $entrepriseId = $user->entreprise_id;
        if (! $entrepriseId) {
            // Compte sans entreprise (hors superadmin) : aucune licence, aucune
            // donnée métier accessible.
            return response()->json([
                'message' => "Aucune entreprise n'est associée à ce compte.",
                'error' => 'LICENCE_ABSENTE',
            ], 403);
        }

        $licence = $this->licences->trouver($entrepriseId);
        $statut = $licence?->statutEffectif() ?? 'absente';

        if ($statut === 'active') {
            return $next($request);
        }

        $messages = [
            'absente' => "Aucune licence active n'est associée à cette entreprise.",
            'expiree' => "La licence de cette entreprise a expiré le {$licence?->date_expiration?->format('d/m/Y')}.",
            'revoquee' => "La licence de cette entreprise a été révoquée.",
        ];

        return response()->json([
            'message' => $messages[$statut] ?? 'Licence invalide.',
            'error' => 'LICENCE_' . strtoupper($statut),
            'licence' => $licence?->toApiArray(),
        ], 403);
    }
}
