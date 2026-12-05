<?php

namespace App\Http\Controllers\Api\Entreprise\Finance;

use App\Http\Controllers\Controller;
use App\Models\Depense;
use App\Models\DocumentJustificatif;
use App\Models\ReceptionFournisseur;
use App\Models\RetourFournisseur;
use App\Services\DocumentJustificatifService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentJustificatifController extends Controller
{
    public function sync(Request $request): JsonResponse
    {
        $entreprise = $request->user()->entreprise_id;
        $justificatifs = DocumentJustificatif::where('entreprise_id', $entreprise)
            ->where('entite_liee_type', (new Depense)->getMorphClass())
            ->whereIn('entite_liee_id', Depense::where('entreprise_id', $entreprise)->select('id'))
            ->orderBy('entite_liee_id')->get(['id', 'entite_liee_id']);

        return response()->json([
            'data' => $justificatifs->pluck('entite_liee_id'),
            'justificatifs' => $justificatifs,
        ]);
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->entite($request)->justificatif()->first()]);
    }

    public function store(Request $request, DocumentJustificatifService $service): JsonResponse
    {
        $donnees = $request->validate([
            'fichier' => 'required|file|max:10240|mimetypes:application/pdf,image/jpeg,image/png',
            'id_depot' => 'sometimes|required|uuid',
        ]);
        $document = $service->deposer($this->entite($request), $request->user()->id, $request->file('fichier'), $donnees['id_depot'] ?? null);

        return response()->json(['data' => $document], $document->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, DocumentJustificatifService $service): Response
    {
        $service->supprimer($this->entite($request), (int) $request->route('documentId'));

        return response()->noContent();
    }

    public function telecharger(Request $request, DocumentJustificatifService $service): StreamedResponse
    {
        $documentId = $request->validate(['document_id' => 'sometimes|required|integer|min:1'])['document_id'] ?? null;
        $document = $this->entite($request)->justificatif()->first();
        abort_if($documentId !== null && $document?->id !== (int) $documentId, 409, 'Le justificatif a changé. Rouvrez la fiche avant de le télécharger.');
        abort_if($document === null, 404);

        return $service->telecharger($document);
    }

    private function entite(Request $request): Depense|ReceptionFournisseur|RetourFournisseur
    {
        $modele = match ($request->route('typeJustificatif')) {
            'receptions-fournisseur' => ReceptionFournisseur::class,
            'retours-fournisseur' => RetourFournisseur::class,
            null => Depense::class,
        };

        return $modele::where('entreprise_id', $request->user()->entreprise_id)->findOrFail((int) $request->route('id'));
    }
}
