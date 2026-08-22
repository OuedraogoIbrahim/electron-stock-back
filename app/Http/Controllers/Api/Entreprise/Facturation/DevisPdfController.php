<?php

namespace App\Http\Controllers\Api\Entreprise\Facturation;

use App\Http\Controllers\Controller;
use App\Models\Devis;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class DevisPdfController extends Controller
{
    public function generate(Devis $devis)
    {
        // Forcer la locale française pour les dates
        \Carbon\Carbon::setLocale('fr');

        // Charger le devis avec ses relations
        $devis->load(['lignes', 'client', 'entreprise', 'facture']);

        // Si l'entreprise n'est pas liée, utiliser l'entreprise de l'utilisateur
        $entreprise = $devis->entreprise;
        if (!$entreprise) {
            $entreprise = Auth::user()->entreprise;
        }

        // Formatage des montants
        $formatMontant = function($montant) {
            return number_format($montant, 2, ',', ' ') . ' XOF';
        };

        $formatDate = function($date) {
            return \Carbon\Carbon::parse($date)->translatedFormat('d F Y');
        };

        // Données pour la vue
        $data = [
            'devis' => $devis,
            'entreprise' => $entreprise,
            'client' => $devis->client,
            'formatMontant' => $formatMontant,
            'formatDate' => $formatDate,
        ];

        // Générer le PDF
        $pdf = Pdf::loadView('devis.pdf', $data);

        // Télécharger le PDF
        return $pdf->download('Devis_' . $devis->numero . '.pdf');
    }
}
