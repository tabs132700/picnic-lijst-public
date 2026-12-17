<?php

namespace App\Http\Controllers;

use App\Services\Picnic\PicnicClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves Picnic product images from our own domain, fetching each image once
 * server-side and keeping it on disk.
 */
class PicnicImageController extends Controller
{
    private const MAX_AGE = 60 * 60 * 24 * 7;

    public function __invoke(Request $request, string $imageId, PicnicClient $picnic): Response
    {
        $size = $request->query('size') === 'large' ? 'large' : 'medium';

        return $this->serve("{$imageId}-{$size}.png", 'image/png', fn () => $picnic->fetchImage($imageId, $size));
    }

    public function recipe(Request $request, string $imageId, PicnicClient $picnic): Response
    {
        $large = $request->query('size') === 'large';

        return $this->serve(
            "recipe-{$imageId}-".($large ? 'large' : 'medium').'.webp',
            'image/webp',
            fn () => $picnic->fetchRecipeImage($imageId, $large),
        );
    }

    /**
     * Puts several photos on disk in one go. This server handles one request at
     * a time, so fetching them one by one makes the last photo wait for the rest.
     */
    public function prepare(Request $request, PicnicClient $picnic): Response
    {
        $data = $request->validate([
            'products' => ['sometimes', 'array', 'max:12'],
            'products.*' => ['string', 'regex:/^[A-Za-z0-9]{1,128}$/'],
            'recipes' => ['sometimes', 'array', 'max:12'],
            'recipes.*' => ['string', 'regex:/^[0-9a-f]{64}$/'],
        ]);

        $disk = Storage::disk('local');
        $paths = [];
        foreach ($data['products'] ?? [] as $id) {
            $paths['products'][$id] = "picnic-images/{$id}-medium.png";
        }
        foreach ($data['recipes'] ?? [] as $id) {
            $paths['recipes'][$id] = "picnic-images/recipe-{$id}-medium.webp";
        }

        $missing = array_map(fn (array $files) => array_filter($files, fn (string $path) => ! $disk->exists($path)), $paths);
        $products = $missing['products'] ?? [];
        $recipes = $missing['recipes'] ?? [];

        if ($products !== [] || $recipes !== []) {
            $ids = fn (array $files) => array_map(strval(...), array_keys($files));

            foreach ($picnic->fetchImages($ids($products), $ids($recipes)) as $id => $body) {
                $disk->put(($products + $recipes)[$id], $body);
            }
        }

        return response()->noContent();
    }

    /** @param  callable(): array{body: string, content_type: string}  $fetch */
    private function serve(string $file, string $type, callable $fetch): Response
    {
        $disk = Storage::disk('local');
        $path = "picnic-images/{$file}";

        if (! $disk->exists($path)) {
            $disk->put($path, $fetch()['body']);
        }

        return response($disk->get($path), 200, [
            'Content-Type' => $type,
            'Cache-Control' => 'public, max-age='.self::MAX_AGE.', immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
