<?php

namespace App\Http\Requests;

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
            'entrepot_id'  => ['required', 'integer', 'exists:entrepots,id'],
            'categorie_id' => ['nullable', 'integer', 'exists:categories_produits,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'entrepot_id.required' => 'L\'entrepôt est obligatoire.',
            'entrepot_id.exists'   => 'L\'entrepôt sélectionné n\'existe pas.',
            'categorie_id.exists'  => 'La catégorie sélectionnée n\'existe pas.',
        ];
    }
}
