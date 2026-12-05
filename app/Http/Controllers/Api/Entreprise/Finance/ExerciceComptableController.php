<?php

namespace App\Http\Controllers\Api\Entreprise\Finance;

use App\Http\Controllers\Controller;
use App\Models\Entreprise;
use App\Models\ExerciceComptable;
use App\Services\ClotureExerciceService;
use App\Services\ExerciceComptableService;
use App\Services\ExportClotureExerciceService;
use App\Services\ImportBalanceMouvementsService;
use App\Services\MouvementsComptablesOdishaService;
use App\Services\PresentationEtatsClotureService;
use App\Services\StockFinalExerciceService;
use App\Services\TableauFluxTresorerieService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ExerciceComptableController extends Controller
{
    public function __construct(private readonly PresentationEtatsClotureService $presentation) {}

    public function index(Request $request): JsonResponse
    {
        $page = ExerciceComptable::where('entreprise_id', $request->user()->entreprise_id)
            ->orderByDesc('date_debut')->orderByDesc('id')->paginate(15, [
                'id', 'entreprise_id', 'user_id', 'date_debut', 'date_fin', 'statut', 'version', 'capital_initial',
                'report_a_nouveau', 'resultat_net', 'date_ouverture', 'date_cloture', 'created_at', 'updated_at',
            ]);

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $exercice = ExerciceComptable::where('entreprise_id', $request->user()->entreprise_id)
            ->with('soldes')->findOrFail($id);

        return response()->json(['data' => $this->presenter($exercice)]);
    }

    public function store(Request $request, ExerciceComptableService $service): JsonResponse
    {
        $donnees = $this->validerBrouillon($request);
        $exercice = $service->enregistrerBrouillon($request->user()->entreprise_id, $request->user()->id, $donnees);

        return response()->json(['data' => $exercice], 201);
    }

    public function update(Request $request, int $id, ExerciceComptableService $service): JsonResponse
    {
        $donnees = $this->validerBrouillon($request) + $request->validate(['version' => 'required|integer|min:1']);
        $exercice = $service->enregistrerBrouillon($request->user()->entreprise_id, $request->user()->id, $donnees, $id);

        return response()->json(['data' => $exercice]);
    }

    public function ouvrir(Request $request, int $id, ExerciceComptableService $service): JsonResponse
    {
        $version = $request->validate(['version' => 'required|integer|min:1'])['version'];

        return response()->json(['data' => $service->ouvrir($request->user()->entreprise_id, $id, (int) $version)]);
    }

    public function destroy(Request $request, int $id, ExerciceComptableService $service): JsonResponse
    {
        $version = $request->validate(['version' => 'required|integer|min:1'])['version'];
        $service->supprimerBrouillon($request->user()->entreprise_id, $id, (int) $version);

        return response()->json(['message' => 'Brouillon supprimé.']);
    }

    public function apercuCloture(Request $request, int $id, ClotureExerciceService $service): JsonResponse
    {
        $donnees = $this->validerCloture($request);

        return DB::transaction(function () use ($request, $id, $service, $donnees) {
            $exercice = ExerciceComptable::where('entreprise_id', $request->user()->entreprise_id)
                ->with('soldes')->findOrFail($id);

            return response()->json([
                'data' => $service->apercu($exercice, $donnees),
                'cloture_possible' => $service->dateEchue($exercice),
            ]);
        });
    }

    public function mouvementsOdisha(Request $request, int $id, MouvementsComptablesOdishaService $service): JsonResponse
    {
        return DB::transaction(function () use ($request, $id, $service) {
            $entreprise = Entreprise::findOrFail($request->user()->entreprise_id);
            $exercice = ExerciceComptable::where('entreprise_id', $entreprise->id)->findOrFail($id);
            abort_unless($exercice->statut === 'ouvert', 409, 'Ouvrez l’exercice avant de préparer sa clôture.');
            $devise = $entreprise->configuration?->devise_defaut ?? 'XOF';

            return response()->json(['data' => $service->proposer($exercice, $devise)]);
        });
    }

    public function stockFinalOdisha(Request $request, int $id, ClotureExerciceService $cloture, StockFinalExerciceService $service): JsonResponse
    {
        return DB::transaction(function () use ($request, $id, $cloture, $service) {
            $entreprise = $request->user()->entreprise;
            $exercice = ExerciceComptable::where('entreprise_id', $entreprise->id)->findOrFail($id);
            abort_unless($exercice->statut === 'ouvert', 409, 'Ouvrez l’exercice avant de proposer son stock final.');
            abort_unless($cloture->dateEchue($exercice), 422, 'La valeur à la date de fin sera disponible après la fin de cette journée.');

            return response()->json(['data' => $service->proposer($exercice, $entreprise->configuration?->devise_defaut ?? 'XOF')]);
        });
    }

    public function importerMouvements(Request $request, int $id, ImportBalanceMouvementsService $service): JsonResponse
    {
        $exercice = ExerciceComptable::where('entreprise_id', $request->user()->entreprise_id)->findOrFail($id);
        abort_unless($exercice->statut === 'ouvert', 409, 'Ouvrez l’exercice avant de préparer sa clôture.');
        $request->validate(['fichier' => 'required|file|max:2048']);

        return response()->json(['data' => $service->importer($request->file('fichier'))]);
    }

    public function cloturer(Request $request, int $id, ClotureExerciceService $service): JsonResponse
    {
        $donnees = $this->validerCloture($request) + $request->validate(['empreinte' => 'required|string|size:64|alpha_num:ascii']);

        $exercice = $service->cloturer($request->user()->entreprise_id, $id, $donnees);

        return response()->json(['data' => $this->presenter($exercice)]);
    }

    public function exporter(Request $request, int $id, string $format, ExportClotureExerciceService $service): Response
    {
        $entreprise = $request->user()->entreprise;
        $exercice = ExerciceComptable::where('entreprise_id', $entreprise->id)->findOrFail($id);
        abort_unless($exercice->statut === 'cloture' && $exercice->cloture !== null, 409, 'Clôturez l’exercice avant d’exporter les états.');

        return $service->telecharger($exercice, $entreprise, $format);
    }

    public function exporterApercu(Request $request, int $id, string $format, ClotureExerciceService $cloture, ExportClotureExerciceService $export): Response
    {
        $donnees = $this->validerCloture($request) + $request->validate(['empreinte' => 'required|string|size:64|alpha_num:ascii']);
        $entreprise = $request->user()->entreprise;

        [$exercice, $apercu] = DB::transaction(function () use ($entreprise, $id, $cloture, $donnees) {
            $exercice = ExerciceComptable::where('entreprise_id', $entreprise->id)->with('soldes')->findOrFail($id);
            $apercu = $cloture->apercu($exercice, $donnees);
            abort_unless(hash_equals($apercu['empreinte'], $donnees['empreinte']), 409, 'Les chiffres ont changé. Recalculez l’aperçu avant de l’exporter.');

            return [$exercice, $apercu];
        });

        return $export->telecharger($exercice, $entreprise, $format, $apercu);
    }

    private function presenter(ExerciceComptable $exercice): array
    {
        $data = $exercice->toArray();
        if ($exercice->cloture !== null) {
            $data['cloture'] = $this->presentation->pourLecture($exercice);
        }

        return $data;
    }

    private function validerBrouillon(Request $request): array
    {
        return $request->validate([
            'date_debut' => 'required|date_format:Y-m-d',
            'date_fin' => 'required|date_format:Y-m-d|after_or_equal:date_debut',
            'soldes' => 'present|array|list|max:500',
            'soldes.*' => 'required|array:compte_syscohada,libelle,debit,credit',
            'soldes.*.compte_syscohada' => ['required', 'string', 'distinct:strict', 'regex:/^[1-5][0-9]{2,7}$/D'],
            'soldes.*.libelle' => 'required|string|max:255',
            'soldes.*.debit' => 'required|numeric|decimal:0,2|min:0|max:9999999999.99',
            'soldes.*.credit' => 'required|numeric|decimal:0,2|min:0|max:9999999999.99',
        ]);
    }

    private function validerCloture(Request $request): array
    {
        return $request->validate([
            'version' => 'required|integer|min:1',
            'dotations_automatiques' => 'required|boolean',
            'empreinte_mouvements' => 'sometimes|string|size:64|alpha_num:ascii',
            'flux_tresorerie' => ['sometimes', 'array:'.implode(',', TableauFluxTresorerieService::RUBRIQUES_SAISISSABLES)],
            'flux_tresorerie.*' => 'required|numeric|decimal:0,2|min:-99999999999999.99|max:99999999999999.99',
            'mouvements' => 'present|array|list|max:500',
            'mouvements.*' => 'required|array:compte_syscohada,libelle,debit,credit',
            'mouvements.*.compte_syscohada' => ['required', 'string', 'distinct:strict', 'regex:/^[1-8][0-9]{2,7}$/D'],
            'mouvements.*.libelle' => 'required|string|max:255',
            'mouvements.*.debit' => 'required|numeric|decimal:0,2|min:0|max:99999999999.99',
            'mouvements.*.credit' => 'required|numeric|decimal:0,2|min:0|max:99999999999.99',
            'stocks' => 'present|array|list|max:500',
            'stocks.*' => 'required|array:compte_syscohada,montant',
            'stocks.*.compte_syscohada' => ['required', 'string', 'distinct:strict', 'regex:/^31[0-9]{1,6}$/D'],
            'stocks.*.montant' => 'required|numeric|decimal:0,2|min:0|max:99999999999.99',
        ]);
    }
}
