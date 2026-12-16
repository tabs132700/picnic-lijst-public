<?php

namespace App\Http\Controllers;

use App\Services\Picnic\PicnicClient;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves Picnic product images from our own domain, fetching each image once
 * server-side and keeping it on disk.
 */
class PicnicImageController extends Controller
{
    private const MAX_AGE = 60 * 60 * 24 * 7;

    public function __invoke(string $imageId, PicnicClient $picnic): Response
    {
        $disk = Storage::disk('local');
        $path = "picnic-images/{$imageId}-tile-medium.webp";

        if (! $disk->exists($path)) {
            $image = $picnic->fetchImage($imageId, 'tile-medium');
            $disk->put($path, $image['body']);
        }

        return response($disk->get($path), 200, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'public, max-age='.self::MAX_AGE.', immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
