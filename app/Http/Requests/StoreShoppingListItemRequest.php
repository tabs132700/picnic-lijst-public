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
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:999'],
            'added_by' => ['nullable', 'string', 'max:40', 'not_regex:/,/'],
        ];
    }

    public function messages(): array
    {
        return [
            'picnic_product_id.*' => __('Dit product kan niet worden toegevoegd (ongeldig product-ID).'),
            'name.*' => __('Dit product kan niet worden toegevoegd (naam ontbreekt).'),
            'price_cents.*' => __('Dit product kan niet worden toegevoegd (ongeldige prijs).'),
            'unit_quantity.*' => __('De inhoud van dit product is ongeldig.'),
            'image_id.*' => __('De afbeelding van dit product is ongeldig.'),
            'added_by.*' => __('Een naam mag maximaal 40 tekens lang zijn, zonder komma.'),
            'quantity.*' => __('Het aantal moet tussen 1 en 999 liggen.'),
        ];
    }
}
