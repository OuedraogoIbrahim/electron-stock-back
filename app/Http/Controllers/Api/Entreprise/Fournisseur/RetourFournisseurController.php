<?php

namespace App\Http\Controllers\Api\Entreprise\Fournisseur;

use App\Http\Controllers\Controller;
use App\Models\ReceptionFournisseur;
use App\Models\RetourFournisseur;
use App\Services\RetourFournisseurService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RetourFournisseurController extends Controller
{
    public function store(Request $request, int $id, RetourFournisseurService $service): JsonResponse
    {
        $donnees = $request->validate([
            'id_local' => 'required|uuid',
            'date_avoir' => 'required|date_format:Y-m-d|before_or_equal:today',
            'reference_avoir' => 'nullable|string|max:150',
            'motif' => 'required|string|max:255',
            'montant_ht' => 'required|numeric|decimal:0,2|min:0|max:9999999999.99',
            'tva_montant' => 'required|numeric|decimal:0,2|min:0|max:9999999999.99',
            'lignes' => 'required|array|list|min:1|max:500',
            'lignes.*' => 'required|array:ligne_reception_fournisseur_id,quantite',
            'lignes.*.ligne_reception_fournisseur_id' => 'required|integer|min:1|distinct',
            'lignes.*.quantite' => 'required|integer|min:1|max:2147483647',
        ]);
        $user = $request->user();
        $retour = $service->enregistrer($user->entreprise_id, $user->id, $id, $donnees);

        return response()->json(['data' => $retour], $retour->wasRecentlyCreated ? 201 : 200);
    }

    public function receptionsImputables(Request $request, int $id): JsonResponse
    {
        $filtres = $request->validate(['recherche' => 'nullable|string|max:150', 'page' => 'sometimes|integer|min:1']);
        $retour = RetourFournisseur::where('entreprise_id', $request->user()->entreprise_id)->findOrFail($id);
        $receptions = $retour->autresReceptionsDuFournisseur()->whereRaw('('.ReceptionFournisseur::SOLDE_RESTANT_SQL.') > 0');
        $recherche = trim($filtres['recherche'] ?? '');
        if ($recherche !== '') {
            $receptions->where(function ($query) use ($recherche) {
                $query->whereLike('reference_facture', '%'.$recherche.'%');
                if (preg_match('/^(?:REC-)?([0-9]+)$/i', $recherche, $numero)) {
                    $query->orWhere('id', (int) $numero[1]);
                }
            });
        }
        $page = $receptions->orderByDesc('created_at')->orderByDesc('id')->paginate(6, [
            'id', 'reference_facture', 'created_at', 'montant_total', 'montant_paye', 'montant_avoirs_imputes',
        ]);

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function comptesRemboursement(Request $request, int $id, RetourFournisseurService $service): JsonResponse
    {
        $retour = RetourFournisseur::where('entreprise_id', $request->user()->entreprise_id)->findOrFail($id);

        return response()->json(['data' => $service->comptesRemboursement($retour->entreprise_id)
            ->orderBy('libelle')->get(['id', 'libelle', 'devise'])]);
    }

    public function utiliserCredit(Request $request, int $id, RetourFournisseurService $service): JsonResponse
    {
        $donnees = $request->validate([
            'id_local' => 'required|uuid',
            'type' => 'required|in:imputation,remboursement',
            'reception_fournisseur_id' => 'nullable|required_if:type,imputation|prohibited_unless:type,imputation|integer|min:1',
            'compte_tresorerie_id' => 'nullable|required_if:type,remboursement|prohibited_unless:type,remboursement|integer|min:1',
            'date_operation' => 'required|date_format:Y-m-d|before_or_equal:today',
            'montant' => 'required|numeric|decimal:0,2|min:0.01|max:9999999999.99',
            'reference' => 'nullable|string|max:100',
        ]);
        $user = $request->user();
        $utilisation = $service->utiliserCredit($user->entreprise_id, $user->id, $id, $donnees);

        return response()->json(['data' => $utilisation], $utilisation->wasRecentlyCreated ? 201 : 200);
    }
}
