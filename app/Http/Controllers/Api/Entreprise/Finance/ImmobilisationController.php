<?php

namespace App\Http\Controllers\Api\Entreprise\Finance;

use App\Http\Controllers\Controller;
use App\Models\Immobilisation;
use App\Services\AmortissementService;
use App\Services\NumerotationService;
use App\Traits\Auditable;
use App\Traits\HandlesIdempotency;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ImmobilisationController extends Controller
{
    use Auditable, HandlesIdempotency;

    public function index(Request $request): JsonResponse
    {
        $filtres = $request->validate([
            'search' => 'sometimes|nullable|string|max:255',
            'compte_syscohada' => 'sometimes|nullable|string|max:8',
            'statut' => 'sometimes|in:enregistree,annulee',
        ]);
        $registre = Immobilisation::where('entreprise_id', $request->user()->entreprise_id);
        $actives = (clone $registre)->where('annulee', false);
        $comptes = (clone $registre)->distinct()->orderBy('compte_syscohada')->pluck('compte_syscohada');
        $query = $registre->withExists('amortissements');

        if (filled($filtres['search'] ?? null)) {
            $terme = '%'.trim($filtres['search']).'%';
            $query->where(fn ($q) => $q->where('libelle', 'like', $terme)
                ->orWhere('numero', 'like', $terme)->orWhere('compte_syscohada', 'like', $terme));
        }
        if (filled($filtres['compte_syscohada'] ?? null)) {
            $query->where('compte_syscohada', $filtres['compte_syscohada']);
        }
        if (isset($filtres['statut'])) {
            $query->where('annulee', $filtres['statut'] === 'annulee');
        }

        $page = $query->orderByDesc('date_acquisition')->orderByDesc('id')->paginate(15);

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
            'comptes' => $comptes,
            'statistiques' => [
                'enregistrees' => $actives->count(),
                'valeur_acquisition' => (float) $actives->sum('valeur_acquisition'),
            ],
        ]);
    }

    public function sync(Request $request): JsonResponse
    {
        $donnees = $request->validate(['updated_since' => 'sometimes|date']);
        $biens = Immobilisation::where('entreprise_id', $request->user()->entreprise_id)
            ->withExists('amortissements')
            ->when(isset($donnees['updated_since']), fn ($query) => $query->where(
                'updated_at', '>=', CarbonImmutable::parse($donnees['updated_since'])->setTimezone(config('app.timezone'))->toDateTimeString()
            ))
            ->orderByDesc('date_acquisition')->orderByDesc('id')->get();

        return response()->json(['data' => $biens]);
    }

    public function store(Request $request, NumerotationService $numerotation): JsonResponse
    {
        $donnees = $this->validerFiche($request);
        $entrepriseId = $request->user()->entreprise_id;

        [$bien, $rejeu] = $this->creerIdempotent(
            Immobilisation::class,
            $donnees['id_local'] ?? null,
            ['entreprise_id' => $entrepriseId],
            fn () => DB::transaction(function () use ($donnees, $entrepriseId, $request, $numerotation) {
                $bien = Immobilisation::create([
                    ...$donnees,
                    'entreprise_id' => $entrepriseId,
                    'user_id' => $request->user()->id,
                    'numero' => $numerotation->suivant($entrepriseId, 'immobilisation'),
                ])->refresh();
                self::logSuccess('create', 'Immobilisation', $bien->id, null, $bien->toArray());

                return $bien;
            }),
        );

        return response()->json(['data' => $bien->loadExists('amortissements'), 'idempotent' => $rejeu], $rejeu ? 200 : 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $donnees = $this->validerFiche($request);
        unset($donnees['id_local']);

        return $this->modifier($request, $id, $donnees);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        return $this->modifier($request, $id, ['annulee' => true]);
    }

    public function amortissements(Request $request, int $id, AmortissementService $service): JsonResponse
    {
        $bien = Immobilisation::where('entreprise_id', $request->user()->entreprise_id)->findOrFail($id);
        $donnees = $request->validate(['date' => 'sometimes|date_format:Y-m-d']);
        $date = CarbonImmutable::parse($donnees['date'] ?? 'today');
        abort_if($bien->annulee, 409, 'Cette immobilisation a été annulée.');

        return response()->json(['data' => [
            'date' => $date->toDateString(),
            ...$service->calculer($bien, $date),
            'dotations' => $bien->amortissements()->orderBy('periode_fin')->get(),
        ]]);
    }

    public function enregistrerAmortissement(Request $request, int $id, AmortissementService $service): JsonResponse
    {
        $bien = Immobilisation::where('entreprise_id', $request->user()->entreprise_id)->findOrFail($id);
        $donnees = $request->validate(['periode_fin' => 'required|date_format:Y-m-d']);
        $dotation = $service->enregistrer($bien, CarbonImmutable::parse($donnees['periode_fin']), $request->user()->id);

        return response()->json(['data' => $dotation], $dotation->wasRecentlyCreated ? 201 : 200);
    }

    private function validerFiche(Request $request): array
    {
        return $request->validate([
            'id_local' => 'nullable|string|max:64',
            'libelle' => 'required|string|max:255',
            'compte_syscohada' => ['required', 'regex:/^2[0-9]{2,7}$/D'],
            'date_acquisition' => 'required|date_format:Y-m-d',
            'date_mise_en_service' => 'required|date_format:Y-m-d|after_or_equal:date_acquisition',
            'valeur_acquisition' => 'required|numeric|decimal:0,2|min:0.01|max:9999999999.99',
            'valeur_residuelle' => 'required|numeric|decimal:0,2|min:0|lte:valeur_acquisition',
            'duree_mois' => 'required|integer|min:0|max:1200',
        ]);
    }

    private function modifier(Request $request, int $id, array $donnees): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;
        $bien = DB::transaction(function () use ($entrepriseId, $id, $donnees) {
            $bien = Immobilisation::where('entreprise_id', $entrepriseId)
                ->lockForUpdate()->findOrFail($id);

            if ($bien->annulee && isset($donnees['annulee'])) {
                return $bien;
            }

            abort_if($bien->annulee || $bien->amortissements()->exists(), 409,
                'La fiche est verrouillée après annulation ou enregistrement d’une dotation.');

            $avant = $bien->toArray();
            $bien->update($donnees);
            self::logSuccess(isset($donnees['annulee']) ? 'annuler' : 'update', 'Immobilisation', $id, $avant, $bien->toArray());

            return $bien;
        });

        return response()->json(['data' => $bien->loadExists('amortissements')]);
    }
}
