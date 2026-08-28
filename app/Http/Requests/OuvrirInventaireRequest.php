<?php

namespace App\Http\Requests;

use App\Rules\ExisteDansEntreprise;
use Illuminate\Foundation\Http\FormRequest;

class OuvrirInventaireRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // L'autorisation est gérée dans le contrôleur
    }

    public function rules(): array
    {
        return [
            'id_local'     => ['nullable', 'string', 'max:64'],
            'entrepot_id'  => ['required', 'integer', new ExisteDansEntreprise('entrepots', 'L\'entrepôt sélectionné n\'existe pas.')],
            'categorie_id' => ['nullable', 'integer', new ExisteDansEntreprise('categories_produits')],
        ];
    }

    /**
     * Les messages `.exists` ont disparu avec les règles `exists:` :
     * `ExisteDansEntreprise` (B4) porte désormais son propre libellé.
     */
    public function messages(): array
    {
        return [
            'entrepot_id.required' => 'L\'entrepôt est obligatoire.',
        ];
    }
}
