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
        $promotions = $this->promotions($json);

        foreach ($this->walk($json) as $node) {
            $product = $this->productFromNode($node, promotions: $promotions);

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
     * Everything the product page says about the product itself. Only its own
     * containers are read: the page also shows other products and recipes.
     *
     * @return array{images: list<string>, highlights: list<string>, description: ?string, contains: list<string>, may_contain: list<string>, ingredients: ?string, nutrition_basis: ?string, nutrition: list<array{label: string, value: string}>, sections: list<array{title: string, text: string}>}
     */
    public function parseDetails(mixed $json): array
    {
        $details = [
            'images' => [], 'highlights' => [], 'description' => null, 'contains' => [], 'may_contain' => [],
            'ingredients' => null, 'nutrition_basis' => null, 'nutrition' => [], 'sections' => [],
        ];

        foreach ($this->walk($json) as $node) {
            $id = $node['id'] ?? null;

            if (! is_string($id)) {
                continue;
            }

            if (preg_match('/^main-image_\d+$/', $id)) {
                foreach ($this->walk($node) as $child) {
                    if ($image = $this->imageId($child['image_id'] ?? null)) {
                        $details['images'][$image] = $image;
                        break;
                    }
                }
            } elseif ($id === 'product-page-highlights') {
                // "Meer __Prijskampioenen__ >" is a link in Picnic's app, not a product property.
                $details['highlights'] = array_values(array_filter($this->texts($node), fn (string $t) => ! str_ends_with($t, '>')));
            } elseif ($id === 'product-page-description') {
                $details['description'] = implode("\n", $this->texts($node)) ?: null;
            } elseif ($id === 'product-page-allergies') {
                $key = null;
                foreach ($this->texts($node) as $text) {
                    $heading = mb_strtolower(rtrim($text, ': '));
                    if ($heading === 'bevat' || $heading === 'bevat mogelijk') {
                        $key = $heading === 'bevat' ? 'contains' : 'may_contain';
                    } elseif ($key !== null) {
                        array_push($details[$key], ...array_values(array_filter(array_map('trim', explode(',', $text)))));
                    }
                }
            } elseif ($id === 'accordion-list') {
                foreach ((array) ($node['pml']['component']['items'] ?? []) as $item) {
                    $this->addSection($details, implode(' ', $this->texts($item['header'] ?? [])), $item['body'] ?? []);
                }
            }
        }

        $details['images'] = array_values($details['images']);

        return $details;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function addSection(array &$details, string $title, mixed $body): void
    {
        $key = mb_strtolower($title);

        if ($key === 'ingrediënten') {
            $text = preg_replace('/^ingrediënten:\s*/iu', '', implode("\n", $this->texts($body)));
            $details['ingredients'] = $text !== '' ? $text : null;
        } elseif ($key === 'voedingswaarde') {
            foreach ($this->walk($body) as $row) {
                $cells = [];
                foreach (is_array($row['children'] ?? null) ? $row['children'] : [] as $cell) {
                    if (is_string($cell['markdown'] ?? null)) {
                        $cells[] = $this->plainText($cell['markdown']);
                    }
                }

                $last = array_key_last($details['nutrition']);

                if (count($cells) === 1 && $last === null) {
                    $details['nutrition_basis'] ??= $cells[0];
                } elseif (count($cells) >= 2 && mb_strtolower($cells[0]) === 'kcal' && $last !== null) {
                    // Picnic splits energy over two rows: "1.470 kJ /" and "351 kcal".
                    $details['nutrition'][$last]['value'] = rtrim($details['nutrition'][$last]['value'], ' /').' / '.$cells[1];
                } elseif (count($cells) >= 2) {
                    $details['nutrition'][] = ['label' => $cells[0], 'value' => $cells[1]];
                }
            }
        } elseif ($key === 'extra informatie') {
            foreach ($this->texts($body) as $text) {
                [$heading, $rest] = array_pad(explode("\n", $text, 2), 2, '');
                $details['sections'][] = trim($rest) === ''
                    ? ['title' => $title, 'text' => $heading]
                    : ['title' => $heading, 'text' => trim($rest)];
            }
        } elseif ($title !== '' && ($text = implode("\n", $this->texts($body))) !== '') {
            $details['sections'][] = ['title' => $title, 'text' => $text];
        }
    }

    /**
     * All non-empty texts below a node, without Picnic's markup.
     *
     * @return list<string>
     */
    public function texts(mixed $node): array
    {
        $texts = [];

        foreach ($this->walk($node) as $child) {
            if (is_string($child['markdown'] ?? null) && ($text = $this->plainText($child['markdown'])) !== '') {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    public function plainText(string $text): string
    {
        return trim(str_replace('**', '', $this->cleanText($text)));
    }

    /**
     * Product quantities in a cart response, keyed by product id.
     *
     * @return array<string, int>
     */
    public function parseCartQuantities(mixed $json): array
    {
        $quantities = [];

        foreach ($this->walk($json) as $node) {
            if (($node['type'] ?? null) !== 'ORDER_ARTICLE' || ! is_string($node['id'] ?? null)) {
                continue;
            }

            foreach ((array) ($node['decorators'] ?? []) as $decorator) {
                if (($decorator['type'] ?? null) === 'QUANTITY' && is_int($decorator['quantity'] ?? null)) {
                    $quantities[$node['id']] = ($quantities[$node['id']] ?? 0) + $decorator['quantity'];
                }
            }
        }

        return $quantities;
    }

    /**
     * Deals are not part of the product node: they sit in the analytics of the
     * tile around it. display_price already includes a price discount.
     *
     * @return array<string, array{label: string, original: int|null}>
     */
    private function promotions(mixed $json): array
    {
        $promotions = [];

        foreach ($this->walk($json) as $tile) {
            $contexts = $tile['analytics']['contexts'] ?? null;

            foreach (is_array($contexts) ? $contexts : [] as $context) {
                $data = $context['data'] ?? null;
                $label = $data['promotion_label'] ?? null;

                if (! is_string($label) || trim($label) === '') {
                    continue;
                }

                $ids = [];
                foreach ($this->walk($tile) as $node) {
                    if (is_string($node['sellingUnit']['id'] ?? null)) {
                        $ids[$node['sellingUnit']['id']] = true;
                    }
                }

                // Only trust a label that clearly belongs to one product.
                if (count($ids) === 1) {
                    $promotions[array_key_first($ids)] = [
                        'label' => $this->cleanText($label),
                        'original' => ($data['show_strikethrough_price'] ?? false) === true
                            ? $this->cents($data['strikethrough_price'] ?? null)
                            : null,
                    ];
                }
            }
        }

        return $promotions;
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
     * @param  array<string, array{label: string, original: int|null}>  $promotions
     */
    private function productFromNode(array $node, string $fallbackPriceKey = 'display_price', array $promotions = []): ?PicnicProduct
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
        $promotion = $promotions[$id] ?? null;
        $original = $promotion['original'] ?? null;

        // The "Family" price is only for paying members: count the normal price.
        if (($promotion['label'] ?? null) === 'Family' && $original > $price) {
            $promotion['label'] = 'Family: € '.number_format($price / 100, 2, ',', '.');
            $price = $original;
        }

        return new PicnicProduct(
            id: (string) $id,
            name: $name,
            priceCents: $price,
            unitQuantity: is_string($unit) && trim($unit) !== '' ? $this->cleanText($unit) : null,
            imageUrl: $imageId ? ($this->imageUrl)($imageId) : null,
            imageId: $imageId,
            promotion: $promotion['label'] ?? null,
            originalPriceCents: $original > $price ? $original : null,
            maxCount: is_int($node['max_count'] ?? null) ? $node['max_count'] : null,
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
        // Including the non-breaking spaces Picnic puts around names.
        return preg_replace('/^[\s\x{A0}]+|[\s\x{A0}]+$/u', '', preg_replace(self::COLOUR_CODE, '', $text) ?? $text) ?? $text;
    }
}
