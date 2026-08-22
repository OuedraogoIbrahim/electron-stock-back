<?php

namespace App\Http\Controllers\Api\Entreprise\Vente;

use App\Http\Controllers\Controller;
use App\Models\Vente;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class VentePdfController extends Controller
{
    public function generate(Request $request, int $id)
    {

        // Forcer la locale française pour les dates
        \Carbon\Carbon::setLocale('fr');

        // Charger la vente avec ses relations
        $vente = Vente::where('entreprise_id', $request->user()->entreprise_id)
            ->with([
                'lignes.produit:id,nom,code_barre',
                'lignes.variante:id,nom',
                'paiements',
                'client:id,nom,telephone,email',
                'entrepot:id,nom',
                'user:id,nom,prenom',
            ])
            ->findOrFail($id);

        // Utiliser l'entreprise de l'utilisateur
        $entreprise = Auth::user()->entreprise;

        // Formatage des montants
        $formatMontant = function($montant) {
            return number_format($montant, 2, ',', ' ') . ' XOF';
        };

        $formatDate = function($date) {
            return \Carbon\Carbon::parse($date)->translatedFormat('d F Y H:i');
        };

        // Données pour la vue
        $data = [
            'vente' => $vente,
            'entreprise' => $entreprise,
            'formatMontant' => $formatMontant,
            'formatDate' => $formatDate,
        ];

        // Générer le PDF avec un format ticket (plus étroit)
        $pdf = Pdf::loadView('ventes.ticket', $data)
            ->setPaper([0, 0, 200, 1000], 'portrait'); // Format ticket

        // Télécharger le PDF
        return $pdf->download('Ticket_' . $vente->numero . '.pdf');
    }
}
