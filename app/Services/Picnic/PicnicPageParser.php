<?php

namespace App\Services\Picnic;

/**
 * Parses the Picnic pages for categories and recipes, and the live cart.
 * Same approach as PicnicResponseParser: look for recognisable nodes anywhere
 * in the tree instead of relying on exact paths.
 */
class PicnicPageParser
{
    private const RECIPE_IMAGE = '~^recipes/([0-9a-f]{64})$~';

    public function __construct(private readonly PicnicResponseParser $parser) {}

    /**
     * Links to category pages of the given level, with their name and picture.
     *
     * @return list<array{id: string, name: string, image_id: ?string}>
     */
    public function parseCategories(mixed $json, int $level): array
    {
        $categories = [];

        foreach ($this->parser->walk($json) as $node) {
            $target = $node['onPress']['target'] ?? null;

            if (! is_string($target) || ! preg_match("/id=L{$level}-category-page-root,category_id=([^,;]+)/", $target, $match)) {
                continue;
            }

            $id = rawurldecode($match[1]);
            $name = $this->parser->texts($node)[0] ?? $node['accessibilityLabel'] ?? null;

            // Picnic's market stalls are empty pages outside their delivery area.
            if (is_string($name) && $name !== '' && ! isset($categories[$id]) && ! str_starts_with($id, 'CustomCatVersmarkt')) {
                $categories[$id] = ['id' => $id, 'name' => $name, 'image_id' => $this->imageId($node)];
            }
        }

        return array_values($categories);
    }

    /**
     * Recipe tiles from the cookbook page or from a recipe search.
     *
     * @return list<array{id: string, name: string, tagline: ?string, time: ?string, image_id: ?string}>
     */
    public function parseRecipes(mixed $json, int $limit): array
    {
        $recipes = [];

        foreach ($this->parser->walk($json) as $node) {
            $nodeId = $node['id'] ?? null;

            if (! is_string($nodeId) || ! preg_match('/^core-(?:recipe-tile-([0-9a-f]+)$|wide-recipe-tile)/', $nodeId, $match)) {
                continue;
            }

            $id = $match[1] ?? $this->recipeIdFromLink($node);

            if ($id === null || isset($recipes[$id])) {
                continue;
            }

            // Cookbook tiles label their texts; search tiles are just title, time.
            $typed = [];
            foreach ($this->parser->walk($node) as $child) {
                if (is_string($child['textType'] ?? null) && is_string($child['markdown'] ?? null)) {
                    $typed[$child['textType']] ??= $this->parser->plainText($child['markdown']);
                }
            }
            $texts = $this->parser->texts($node);
            $name = $typed['SUBTITLE1'] ?? $texts[0] ?? null;

            if ($name === null || $name === '') {
                continue;
            }

            $recipes[$id] = [
                'id' => $id,
                'name' => $name,
                'tagline' => $typed['SUBTITLE2'] ?? null,
                'time' => str_replace('minuten', 'min', $typed['BODY2'] ?? $texts[1] ?? '') ?: null,
                'image_id' => $this->recipeImageId($node),
            ];

            if (count($recipes) >= $limit) {
                break;
            }
        }

        return array_values($recipes);
    }

    /**
     * One recipe with its products. "core" ingredients have to be bought,
     * "cupboard" ones are usually already at home.
     *
     * @return array<string, mixed>|null
     */
    public function parseRecipe(mixed $json, string $id): ?array
    {
        $recipe = ['id' => $id, 'name' => null, 'description' => null, 'time' => null, 'portions' => null, 'image_id' => null, 'ingredients' => [], 'steps' => []];
        $state = [];
        $tiles = [];

        foreach ($this->parser->walk($json) as $node) {
            $nodeId = $node['id'] ?? null;

            if (! is_string($nodeId)) {
                continue;
            }

            if ($nodeId === 'sellableContentState') {
                $state = $state ?: (array) ($node['state']['ingredientsState'] ?? []);
            } elseif ($nodeId === 'sellablePageState') {
                $recipe['portions'] ??= is_int($node['state']['portions'] ?? null) ? $node['state']['portions'] : null;
            } elseif ($nodeId === 'selling-group-details-heading' && $recipe['name'] === null) {
                [$recipe['name'], $recipe['description']] = $this->heading($node);
            } elseif ($nodeId === 'selling-group-time-and-price-section') {
                foreach ($this->parser->texts($node) as $text) {
                    if ($recipe['time'] === null && preg_match('/^\d.*\b(?:min|u|uur)\b/u', $text)) {
                        $recipe['time'] = $text;
                    }
                }
            } elseif ($nodeId === 'selling-group-details-image') {
                $recipe['image_id'] ??= $this->recipeImageId($node);
            } elseif ($nodeId === 'instructions-section' && $recipe['steps'] === []) {
                $recipe['steps'] = array_values(array_filter(
                    $this->parser->texts($node), fn (string $text) => ! preg_match('/^Stap \d+$/', $text),
                ));
            } elseif (str_starts_with($nodeId, 'core-wide-selling-unit-tile-')) {
                $tiles[substr($nodeId, 28)] ??= $this->ingredientTile($node);
            }
        }

        foreach ($state as $ingredient) {
            $tile = $tiles[$ingredient['ingredientId'] ?? ''] ?? null;

            foreach ($tile === null ? [] : (array) ($ingredient['sellingUnits'] ?? []) as $unitId => $unit) {
                $price = ($tile['family'] ? $unit['referencePrice'] ?? null : null) ?? $unit['price'] ?? null;

                if (! is_numeric($price)) {
                    continue;
                }

                $recipe['ingredients'][] = [
                    'id' => (string) ($unit['sellingUnitId'] ?? $unitId),
                    ...array_diff_key($tile, ['family' => true]),
                    'price_cents' => (int) round($price),
                    'quantity' => min(99, max(1, (int) ($unit['requiredAmount'] ?? 1))),
                    'cupboard' => ($ingredient['ingredientType'] ?? null) !== 'CORE',
                    'available' => ($ingredient['isAvailable'] ?? true) === true,
                ];
            }
        }

        return $recipe['name'] === null ? null : $recipe;
    }

    /**
     * @return array{items: list<array<string, mixed>>, count: int, total_cents: int, missing_cents: int, slot: array{start: string, end: string, order_before: ?string}|null}
     */
    public function parseCart(mixed $json): array
    {
        $items = [];

        foreach (is_array($json) ? (array) ($json['items'] ?? []) : [] as $line) {
            foreach ((array) ($line['items'] ?? []) as $article) {
                if (($article['type'] ?? null) !== 'ORDER_ARTICLE' || ! is_string($article['id'] ?? null)) {
                    continue;
                }

                $quantity = $this->parser->parseCartQuantities([$article])[$article['id']] ?? 1;
                $image = $article['image_ids'][0] ?? null;

                $items[] = [
                    'id' => $article['id'],
                    'name' => $this->parser->plainText((string) ($article['name'] ?? '')),
                    'unit_quantity' => $article['unit_quantity'] ?? null,
                    'price_cents' => (int) ($article['price'] ?? 0),
                    'quantity' => $quantity,
                    'line_total_cents' => (int) (count($line['items']) === 1 ? $line['display_price'] ?? $line['price'] ?? 0 : ($article['price'] ?? 0) * $quantity),
                    'image_id' => is_string($image) ? $image : null,
                ];
            }
        }

        $total = (int) ($json['total_price'] ?? 0);
        $slot = null;

        foreach ((array) ($json['delivery_slots'] ?? []) as $candidate) {
            if (isset($candidate['slot_id']) && $candidate['slot_id'] === ($json['selected_slot']['slot_id'] ?? null)) {
                $slot = $candidate;
            }
        }

        return [
            'items' => $items,
            'count' => array_sum(array_column($items, 'quantity')),
            'total_cents' => $total,
            'missing_cents' => max(0, (int) ($slot['minimum_order_value'] ?? 0) - $total),
            'slot' => isset($slot['window_start'], $slot['window_end']) ? [
                'start' => $slot['window_start'],
                'end' => $slot['window_end'],
                'order_before' => $slot['cut_off_time'] ?? null,
            ] : null,
        ];
    }

    /**
     * The first delivery to come, from a list of current deliveries.
     *
     * @return array{start: string, end: string}|null
     */
    public function parseNextDelivery(mixed $json): ?array
    {
        $next = null;

        foreach (is_array($json) ? $json : [] as $delivery) {
            if (! is_array($delivery) || in_array($delivery['status'] ?? null, ['CANCELLED', 'COMPLETED'], true)) {
                continue;
            }

            // Close to delivery Picnic gives a narrower time than the chosen slot.
            $start = $delivery['eta2']['start'] ?? $delivery['slot']['window_start'] ?? null;
            $end = $delivery['eta2']['end'] ?? $delivery['slot']['window_end'] ?? null;

            if (is_string($start) && is_string($end) && ($next === null || strtotime($start) < strtotime($next['start']))) {
                $next = ['start' => $start, 'end' => $end];
            }
        }

        return $next;
    }

    /**
     * Orders delivered after the given moment or still to come, newest first,
     * with the amount when Picnic gives it here.
     *
     * @return list<array{id: string, at: string, cents: int|null}>
     */
    public function parseRecentDeliveries(mixed $json, int $since): array
    {
        $found = [];

        foreach (is_array($json) ? $json : [] as $delivery) {
            $id = $delivery['delivery_id'] ?? $delivery['id'] ?? null;
            $at = $delivery['slot']['window_start'] ?? null;

            if (($delivery['status'] ?? null) !== 'CANCELLED' && is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) && is_string($at) && strtotime($at) >= $since) {
                $found[] = ['id' => $id, 'at' => $at, 'cents' => $this->orderTotal($delivery)];
            }
        }

        usort($found, fn (array $a, array $b) => strtotime($b['at']) <=> strtotime($a['at']));

        return $found;
    }

    /** Cents of all orders in one delivery, or null when there is no amount. */
    public function orderTotal(mixed $delivery): ?int
    {
        $total = null;
        $orders = is_array($delivery) ? ($delivery['orders'] ?? null) : null;

        foreach (is_array($orders) ? $orders : [] as $order) {
            $cents = $order['checkout_total_price'] ?? $order['total_price'] ?? null;

            if (is_int($cents) && ($order['status'] ?? null) !== 'CANCELLED') {
                $total = ($total ?? 0) + $cents;
            }
        }

        return $total;
    }

    /** @return array{?string, ?string} title (the largest text) and the text after it */
    private function heading(array $node): array
    {
        $texts = [];
        $title = null;

        foreach ($this->parser->walk($node) as $child) {
            if (is_string($child['markdown'] ?? null) && ($text = $this->parser->plainText($child['markdown'])) !== '') {
                $texts[] = [$text, (int) ($child['textAttributes']['size'] ?? 0)];
                $last = array_key_last($texts);
                $title = $title === null || $texts[$last][1] > $texts[$title][1] ? $last : $title;
            }
        }

        return $title === null ? [null, null] : [$texts[$title][0], $texts[$title + 1][0] ?? null];
    }

    /** @return array{name: string, unit_quantity: ?string, needed: ?string, image_id: ?string, family: bool}|null */
    private function ingredientTile(array $node): ?array
    {
        $name = $brand = $unit = $needed = null;
        $family = false;

        foreach ($this->parser->walk($node) as $child) {
            if (! is_string($child['markdown'] ?? null) || ($text = $this->parser->plainText($child['markdown'])) === '') {
                continue;
            }

            if ($text === 'Family') {
                $family = true;
            } elseif (($child['textType'] ?? null) === 'SUBTITLE1') {
                $name ??= $text;
            } elseif (preg_match('/^\((.+) nodig\)$/u', $text, $match)) {
                $needed = $match[1];
            } elseif ($name !== null && $text !== '>' && ! preg_match('/^\d+\.\d\d$/', $text)) {
                // The brand is colour-coded, the pack size is not.
                if (str_contains($child['markdown'], '#(')) {
                    $brand ??= $text;
                } else {
                    $unit = $text;
                }
            }
        }

        return $name === null ? null : [
            'name' => trim("{$brand} {$name}"),
            'unit_quantity' => $unit,
            'needed' => $needed,
            'image_id' => $this->imageId($node),
            'family' => $family,
        ];
    }

    private function recipeIdFromLink(array $node): ?string
    {
        foreach ($this->parser->walk($node) as $child) {
            if (is_string($child['target'] ?? null) && preg_match('/selling_group_id=([0-9a-f]+)/', $child['target'], $match)) {
                return $match[1];
            }
        }

        return null;
    }

    private function recipeImageId(array $node): ?string
    {
        foreach ($this->parser->walk($node) as $child) {
            if (is_string($child['source']['id'] ?? null) && preg_match(self::RECIPE_IMAGE, $child['source']['id'], $match)) {
                return $match[1];
            }
        }

        return null;
    }

    /** First product or category picture; app icons have a slash in their id. */
    private function imageId(array $node): ?string
    {
        foreach ($this->parser->walk($node) as $child) {
            if (is_string($child['source']['id'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $child['source']['id'])) {
                return $child['source']['id'];
            }
        }

        return null;
    }
}
