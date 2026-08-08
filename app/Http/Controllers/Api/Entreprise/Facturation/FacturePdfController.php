<?php

namespace App\Http\Controllers\Api\Entreprise\Facturation;

use App\Http\Controllers\Controller;
use App\Models\Facture;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class FacturePdfController extends Controller
{
    public function generate(Facture $facture)
    {
        Log::info("Génération PDF pour facture ID: " . $facture->id);

        // Forcer la locale française pour les dates
        \Carbon\Carbon::setLocale('fr');

        // Charger la facture avec ses relations
        $facture->load(['lignes', 'paiements', 'client', 'entreprise']);
        Log::info($facture);

        // Si l'entreprise n'est pas liée, utiliser l'entreprise de l'utilisateur
        $entreprise = $facture->entreprise;
        if (!$entreprise) {
            $entreprise = Auth::user()->entreprise;
            Log::info("Entreprise non liée à la facture, utilisation de l'entreprise de l'utilisateur");
        }

        Log::info("Entreprise utilisée: " . ($entreprise ? $entreprise->nom : 'null'));

        // Formatage des montants
        $formatMontant = function($montant) {
            return number_format($montant, 2, ',', ' ') . ' XOF';
        };

        $formatDate = function($date) {
            return \Carbon\Carbon::parse($date)->translatedFormat('d F Y');
        };

        // Données pour la vue
        $data = [
            'facture' => $facture,
            'entreprise' => $entreprise,
            'client' => $facture->client,
            'formatMontant' => $formatMontant,
            'formatDate' => $formatDate,
        ];

        // Générer le PDF
        $pdf = Pdf::loadView('factures.pdf', $data);

        // Télécharger le PDF
        return $pdf->download('Facture_' . $facture->numero . '.pdf');
    }
}
