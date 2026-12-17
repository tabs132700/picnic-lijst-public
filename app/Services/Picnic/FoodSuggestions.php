<?php

namespace App\Services\Picnic;

use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * Something new to eat that works at an office: ready to eat, or made with
 * nothing but an airfryer. Picnic has no such label, so only products and
 * recipes that clearly say it are used.
 */
class FoodSuggestions
{
    /** Search term => names that are complete meals and need no cooking. */
    private const READY_TO_EAT = [
        'maaltijdsalade' => '/^maaltijdsalade|(pasta|couscous|quinoa)salade/iu',
        'sandwich' => '/^the bread office sandwich/iu',
    ];

    /** Plain fries are left out: nothing new to try. */
    private const AIRFRYER = [
        'airfryer' => '/^(?!.*(friet|frites|frieten)).*airfryer/iu',
        'airfryer snacks' => '/^(?!.*(friet|frites|frieten)).*airfryer/iu',
    ];

    private const MAX_MINUTES = 45;

    /** Words in the steps that mean an airfryer alone is not enough. */
    private const NEEDS_KITCHEN = '/pan\b|pannen\b|pannetje|\bwok|\boven\b|\bkook|\bkoken|\bgekookt|fornuis|barbecue/iu';

    private const RECIPE_PORTIONS = 4;

    /** Each check asks Picnic for one recipe, so only a few at a time. */
    private const MAX_RECIPE_CHECKS = 6;

    private const REMEMBER_SECONDS = 60 * 60 * 24;

    public function __construct(private readonly PicnicClient $picnic, private readonly Cache $cache) {}

    /**
     * The same for everyone on one day; a higher $turn gives the next idea.
     * Products take turns: ready to eat, then for the airfryer.
     *
     * @param  'product'|'recipe'  $type
     * @return array{type: 'product'|'recipe', place: 'ready'|'airfryer', item: array<string, mixed>}|null
     */
    public function pick(string $type, string $day, int $turn): ?array
    {
        if ($type === 'recipe') {
            return $this->recipe($day, $turn);
        }

        $ready = fn () => $this->product(self::READY_TO_EAT, 'ready', $day, intdiv($turn, 2));
        $airfryer = fn () => $this->product(self::AIRFRYER, 'airfryer', $day, intdiv($turn, 2));

        return $turn % 2 === 0 ? $ready() ?? $airfryer() : $airfryer() ?? $ready();
    }

    /** @param  array<string, string>  $searches */
    private function product(array $searches, string $place, string $day, int $round): ?array
    {
        $products = [];

        foreach ($searches as $term => $pattern) {
            foreach ($this->picnic->search($term) as $product) {
                if (preg_match($pattern, $product->name)) {
                    $products[$product->id] = $product->toArray();
                }
            }
        }

        $products = $this->shuffled($products, $day);

        return $products === [] ? null : ['type' => 'product', 'place' => $place, 'item' => $products[$round % count($products)]];
    }

    private function recipe(string $day, int $round): ?array
    {
        $recipes = $this->shuffled(array_filter(
            $this->picnic->recipes('airfryer'),
            fn (array $recipe) => str_contains(mb_strtolower($recipe['name']), 'airfryer')
                && preg_match('/^(\d+) min$/', (string) $recipe['time'], $m) && (int) $m[1] <= self::MAX_MINUTES,
        ), $day);

        $suitable = [];
        $checks = 0;

        foreach ($recipes as $recipe) {
            $key = 'picnic.airfryer_only.'.$recipe['id'];
            $fits = $this->cache->get($key);

            if ($fits === null) {
                if (++$checks > self::MAX_RECIPE_CHECKS) {
                    break;
                }
                $fits = $this->onlyNeedsAirfryer($recipe['id']);
                $this->cache->put($key, $fits, self::REMEMBER_SECONDS);
            }

            if ($fits) {
                $suitable[] = $recipe;
            }

            if (count($suitable) > $round) {
                break;
            }
        }

        return $suitable === [] ? null : ['type' => 'recipe', 'place' => 'airfryer', 'item' => $suitable[$round % count($suitable)]];
    }

    private function onlyNeedsAirfryer(string $id): bool
    {
        try {
            $steps = implode(' ', $this->picnic->recipe($id, self::RECIPE_PORTIONS)['steps'] ?? []);
        } catch (PicnicAuthException $e) {
            throw $e;
        } catch (PicnicException) {
            return false;
        }

        return stripos($steps, 'airfryer') !== false && ! preg_match(self::NEEDS_KITCHEN, $steps);
    }

    /**
     * A different order every day, but the same one all day.
     *
     * @param  array<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function shuffled(array $items, string $day): array
    {
        usort($items, fn (array $a, array $b) => md5($day.$a['id']) <=> md5($day.$b['id']));

        return $items;
    }
}
