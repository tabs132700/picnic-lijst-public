<?php

namespace App\Http\Controllers;

use App\Services\Picnic\Allergens;
use App\Services\Picnic\PicnicClient;
use Illuminate\Http\JsonResponse;

class PicnicProductController extends Controller
{
    public function __invoke(string $productId, PicnicClient $picnic): JsonResponse
    {
        $details = $picnic->productDetails($productId);

        if ($details === null) {
            return response()->json(['message' => __('Picnic geeft geen informatie over dit product.')], 404);
        }

        $details['allergens'] = Allergens::from($details);
        $details['images'] = array_map(fn (string $id) => [
            'thumb' => route('picnic.image', $id),
            'large' => route('picnic.image', ['imageId' => $id, 'size' => 'large']),
        ], $details['images']);

        // Details are cached for everyone, so their texts are translated here.
        $details['diet'] = array_map(fn (array $fact) => [
            ...$fact, 'title' => __($fact['title']), 'text' => $this->translate($fact['text']),
        ], $details['diet']);

        return response()->json(['product' => $details]);
    }

    private function translate(string $text): string
    {
        return match (true) {
            __($text) !== $text => __($text),
            (bool) preg_match('/^Bevat (.+)\.$/u', $text, $match) => __('Bevat :ingredient.', ['ingredient' => __($match[1])]),
            (bool) preg_match('/^Volgens Picnic: (.+)$/us', $text, $match) => __('Volgens Picnic: :quote', ['quote' => $match[1]]),
            default => $text,
        };
    }
}
