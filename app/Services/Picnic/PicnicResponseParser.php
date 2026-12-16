<?php

namespace App\Services\Picnic;

/**
 * Defensive parsing of Picnic's undocumented, nested JSON.
 *
 * Picnic has served search results in at least two shapes:
 *  - old: GET /search → a list of groups, each with "items" of type SINGLE_ARTICLE
 *  - new: GET /pages/search-page-results → a "PML" UI tree in which each product
 *    is a SELLING_UNIT_TILE whose "sellingUnit" holds the product fields
 *
 * Instead of relying on either path, we walk the whole tree and collect every
 * node that looks like a product (has id, name and display_price).
 */
class PicnicResponseParser
{
    /** Picnic inline colour codes: "#(#333333)text#(#333333)" or "#(GREEN1)text#(GREEN1)". */
    private const COLOUR_CODE = '/#\((?:#[0-9A-Fa-f]{6}|[A-Z][A-Z0-9_]*)\)/';

    private const IMAGE_ID = '/^[A-Za-z0-9]{1,128}$/';

    /**
     * @param  callable(string): string  $imageUrl  builds an image URL from an image id
     */
    public function __construct(private $imageUrl) {}

    /**
     * @return list<PicnicProduct>
     */
    public function parseSearch(mixed $json, int $limit = 30): array
    {
        $products = [];

        foreach ($this->walk($json) as $node) {
            $product = $this->productFromNode($node);

            if ($product === null || isset($products[$product->id])) {
                continue;
            }

            $products[$product->id] = $product;

            if (count($products) >= $limit) {
                break;
            }
        }

        return array_values($products);
    }

    /**
     * Parse a product-details response. First looks for a product-shaped node
     * with the requested id (old /articles/{id} style), then falls back to the
     * product-details PML page: HEADER1 title, first non-crossed PRICE node and
     * first image_gallery image.
     */
    public function parseProduct(mixed $json, string $id): ?PicnicProduct
    {
        foreach ($this->walk($json) as $node) {
            if ((string) ($node['id'] ?? '') === $id && ($product = $this->productFromNode($node, 'price'))) {
                return $product;
            }
        }

        $name = null;
        $price = null;
        $imageId = null;
        $unitQuantity = null;

        foreach ($this->walk($json) as $node) {
            if ($name === null && ($node['textType'] ?? null) === 'HEADER1' && is_string($node['markdown'] ?? $node['text'] ?? null)) {
                $name = $this->cleanText($node['markdown'] ?? $node['text']);
            }

            if ($price === null && ($node['type'] ?? null) === 'PRICE' && empty($node['isCrossed'])) {
                $price = $this->cents($node['price'] ?? null);
            }

            if ($imageId === null && ($node['type'] ?? null) === 'image_gallery') {
                $imageId = $this->imageId($node['image_id'] ?? null);
            }

            // Pack size: a colour-coded text starting with a digit ("500 gram", "6 stuks").
            if ($unitQuantity === null && is_string($node['markdown'] ?? null) && str_contains($node['markdown'], '#(')) {
                $text = $this->cleanText($node['markdown']);
                if ($text !== '' && ctype_digit($text[0])) {
                    $unitQuantity = $text;
                }
            }
        }

        if ($name === null || $name === '' || $price === null) {
            return null;
        }

        return new PicnicProduct(
            id: $id,
            name: $name,
            priceCents: $price,
            unitQuantity: $unitQuantity,
            imageUrl: $imageId ? ($this->imageUrl)($imageId) : null,
            imageId: $imageId,
        );
    }

    /**
     * Depth-first walk yielding every associative array (JSON object) in the tree,
     * including objects nested inside lists.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function walk(mixed $node): \Generator
    {
        if (! is_array($node)) {
            return;
        }

        if (! array_is_list($node)) {
            yield $node;
        }

        foreach ($node as $value) {
            if (is_array($value)) {
                yield from $this->walk($value);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function productFromNode(array $node, string $fallbackPriceKey = 'display_price'): ?PicnicProduct
    {
        $id = $node['id'] ?? null;
        $name = $node['name'] ?? null;

        if (! (is_string($id) || is_int($id)) || (string) $id === '' || ! is_string($name)) {
            return null;
        }

        $price = $this->cents($node['display_price'] ?? $node[$fallbackPriceKey] ?? null);
        $name = $this->cleanText($name);

        if ($price === null || $name === '') {
            return null;
        }

        $imageId = $this->imageId($node['image_id'] ?? null);
        $unit = $node['unit_quantity'] ?? null;

        return new PicnicProduct(
            id: (string) $id,
            name: $name,
            priceCents: $price,
            unitQuantity: is_string($unit) && trim($unit) !== '' ? $this->cleanText($unit) : null,
            imageUrl: $imageId ? ($this->imageUrl)($imageId) : null,
            imageId: $imageId,
        );
    }

    /**
     * Prices are integer cents; some endpoints send floats (1035.0).
     */
    private function cents(mixed $value): ?int
    {
        if (is_bool($value) || ! (is_int($value) || is_float($value)) || $value < 0) {
            return null;
        }

        return (int) round($value);
    }

    private function imageId(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::IMAGE_ID, $value) ? $value : null;
    }

    private function cleanText(string $text): string
    {
        return trim(preg_replace(self::COLOUR_CODE, '', $text) ?? $text);
    }
}
