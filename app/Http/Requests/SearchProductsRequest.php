<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SearchProductsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('q'))) {
            $this->merge(['q' => trim($this->input('q'))]);
        }
    }

    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:2', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'q.required' => __('Vul een zoekterm in.'),
            'q.string' => __('Vul een geldige zoekterm in.'),
            'q.min' => __('Typ minstens 2 tekens om te zoeken.'),
            'q.max' => __('De zoekterm mag maximaal 100 tekens zijn.'),
        ];
    }
}
