<?php

namespace App\Http\Requests;

use App\Models\Produit;
use App\Rules\ExisteDansEntreprise;
use Illuminate\Foundation\Http\FormRequest;

class MouvementStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // L'autorisation (permission stock.create) est gérée dans le controller
    }

    public function rules(): array
    {
        return [
            // Clé d'idempotence générée par le client pour les écritures offline
            'id_local'                => ['nullable', 'string', 'max:64'],
            'type'                    => ['required', 'string', 'in:entree,sortie,transfert,ajustement'],
            'produit_id'              => ['required', 'integer', new ExisteDansEntreprise('produits')],
            'variante_id'             => ['nullable', 'integer', new ExisteDansEntreprise('variantes_produits')],
            'entrepot_id'             => ['required', 'integer', new ExisteDansEntreprise('entrepots')],
            'entrepot_destination_id' => ['nullable', 'integer', new ExisteDansEntreprise('entrepots', 'Cet entrepôt de destination n\'existe pas.'), 'different:entrepot_id', 'required_if:type,transfert'],
            'quantite'                => ['required', 'integer', 'min:1'],
            'prix_achat_unitaire'     => ['nullable', 'numeric', 'min:0'],
            'motif'                   => ['nullable', 'string', 'max:500', 'required_if:type,ajustement'],
            'sens'                    => ['nullable', 'string', 'in:positif,negatif', 'required_if:type,ajustement'],
            'source_type'             => ['nullable', 'string', 'max:100'],
            'source_id'               => ['nullable', 'integer'],
            // Lot spécifique (bypass méthode globale FIFO/LIFO/CMP)
            'lot_id'                  => ['nullable', 'integer', new ExisteDansEntreprise('stock_lots')],
        ];
    }

    /**
     * Les messages d'inexistence ne figurent plus ici : les références sont
     * validées par `ExisteDansEntreprise` (B4), qui porte son propre libellé.
     * Une clé `.exists` resterait inerte, la règle `exists:` ayant disparu.
     */
    public function messages(): array
    {
        return [
            'type.required'                    => 'Le type de mouvement est obligatoire.',
            'type.in'                          => 'Le type doit être : entree, sortie, transfert ou ajustement.',
            'produit_id.required'              => 'Le produit est obligatoire.',
            'entrepot_id.required'             => 'L\'entrepôt est obligatoire.',
            'entrepot_destination_id.required_if' => 'L\'entrepôt de destination est obligatoire pour un transfert.',
            'entrepot_destination_id.different'   => 'L\'entrepôt de destination doit être différent de l\'entrepôt source.',
            'quantite.required'                => 'La quantité est obligatoire.',
            'quantite.integer'                 => 'La quantité doit être un entier.',
            'quantite.min'                     => 'La quantité doit être au moins 1.',
            'prix_achat_unitaire.numeric'      => 'Le prix d\'achat doit être un nombre.',
            'prix_achat_unitaire.min'          => 'Le prix d\'achat ne peut pas être négatif.',
            'motif.required_if'                => 'Le motif est obligatoire pour un ajustement.',
            'sens.required_if'                 => 'Le sens (positif/negatif) est obligatoire pour un ajustement.',
            'sens.in'                          => 'Le sens doit être "positif" ou "negatif".',
            'lot_id.integer'                   => 'L\'identifiant du lot doit être un entier.',
        ];
    }

    /**
     * Validations supplémentaires après les règles de base.
     * Vérifie que variante_id est fourni si le produit a des variantes.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->filled('produit_id')) {
                $produit = Produit::find($this->produit_id);

                if ($produit && $produit->a_variantes && empty($this->variante_id)) {
                    $validator->errors()->add(
                        'variante_id',
                        'Ce produit a des variantes : vous devez préciser la variante concernée.'
                    );
                }
            }
        });
    }
}
