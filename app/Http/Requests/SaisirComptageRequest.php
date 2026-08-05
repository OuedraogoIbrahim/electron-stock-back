<?php

namespace App\Http\Requests;

use App\Models\Configuration;
use App\Models\LigneInventaire;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SaisirComptageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'quantite_comptee' => ['required', 'integer', 'min:0'],
            'ecart_confirme'   => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Validation supplémentaire après la validation de base :
     * Si l'écart (indicatif, basé sur le snapshot) dépasse le seuil configuré,
     * l'utilisateur doit explicitement confirmer avec ecart_confirme = true.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->failed()) {
                return;
            }

            /** @var LigneInventaire|null $ligne */
            $ligne = $this->route('ligne');
            if (! $ligne) {
                return;
            }

            $quantiteComptee  = (int) $this->input('quantite_comptee');
            $quantiteRef      = $ligne->quantite_theorique_ouverture;
            $ecartConfirme    = $this->boolean('ecart_confirme');

            // Pas d'écart si quantité de référence = 0 (éviter division par zéro)
            if ($quantiteRef === 0) {
                return;
            }

            $ecartPourcentage = abs($quantiteComptee - $quantiteRef) / $quantiteRef * 100;

            // Récupérer le seuil configuré pour l'entreprise
            $user   = $this->user();
            $config = Configuration::where('entreprise_id', $user?->entreprise_id)->first();
            $seuil  = $config?->seuil_alerte_ecart_inventaire_pourcentage ?? 20;

            if ($ecartPourcentage > $seuil && ! $ecartConfirme) {
                $v->errors()->add(
                    'ecart_confirme',
                    "L'écart de " . round($ecartPourcentage, 1) . "% dépasse le seuil d'alerte de {$seuil}%. "
                    . "Veuillez confirmer explicitement cet écart en passant `ecart_confirme: true`."
                );
            }
        });
    }

    public function messages(): array
    {
        return [
            'quantite_comptee.required' => 'La quantité comptée est obligatoire.',
            'quantite_comptee.integer'  => 'La quantité comptée doit être un entier.',
            'quantite_comptee.min'      => 'La quantité comptée ne peut pas être négative.',
        ];
    }
}
