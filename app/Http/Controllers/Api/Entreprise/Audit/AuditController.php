<?php

namespace App\Http\Controllers\Api\Entreprise\Audit;

use App\Http\Controllers\Controller;
use App\Models\JournalActivite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditController extends Controller
{
    /**
     * GET /entreprise/audit
     * Consultation paginée et filtrable du journal d'activité de l'entreprise.
     * Optionnel: permission 'audit.view' (sera vérifiée par middleware si existant).
     */
    public function index(Request $request): JsonResponse
    {
        $entrepriseId = $request->user()->entreprise_id;

        $query = JournalActivite::where('entreprise_id', $entrepriseId)
            ->with(['user:id,nom,prenom,email'])
            ->latest('created_at');

        // Filtre par date exacte
        if ($request->filled('date')) {
            $query->whereDate('created_at', $request->date);
        }

        // Filtre par plage de dates (date_debut / date_fin)
        if ($request->filled('date_debut')) {
            $query->where('created_at', '>=', $request->date_debut . ' 00:00:00');
        }
        if ($request->filled('date_fin')) {
            $query->where('created_at', '<=', $request->date_fin . ' 23:59:59');
        }

        // Filtre par statut (success / failure)
        if ($request->filled('statut')) {
            $query->where('statut', $request->statut);
        }

        // Filtre par action (login, logout, create, update, delete, etc.)
        if ($request->filled('action')) {
            $query->where('action', $request->action);
        }

        // Filtre par utilisateur (user_id)
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        // Pagination par 20
        $logs = $query->paginate(20);

        return response()->json($logs);
    }
}
