<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The product data comes from our own search results (served by this app).
 * The image is sent as a Picnic image id; the URL is built server-side so no
 * arbitrary URLs end up in the database.
 */
class StoreShoppingListItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'picnic_product_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:255'],
            'price_cents' => ['required', 'integer', 'min:0', 'max:10000000'],
            'unit_quantity' => ['nullable', 'string', 'max:255'],
            'image_id' => ['nullable', 'string', 'max:128', 'regex:/^[A-Za-z0-9]+$/'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:99'],
        ];
    }

    public function messages(): array
    {
        return [
            'picnic_product_id.*' => 'Dit product kan niet worden toegevoegd (ongeldig product-ID).',
            'name.*' => 'Dit product kan niet worden toegevoegd (naam ontbreekt).',
            'price_cents.*' => 'Dit product kan niet worden toegevoegd (ongeldige prijs).',
            'unit_quantity.*' => 'De inhoud van dit product is ongeldig.',
            'image_id.*' => 'De afbeelding van dit product is ongeldig.',
            'quantity.*' => 'Het aantal moet tussen 1 en 99 liggen.',
        ];
    }
}
