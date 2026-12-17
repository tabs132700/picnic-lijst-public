<?php

namespace App\Services;

use App\Models\ShoppingList;
use App\Models\ShoppingListItem;
use App\Services\Picnic\PicnicClient;
use App\Services\Picnic\PicnicException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Remembers what each list put in the Picnic cart, so that deleting it from the
 * list takes exactly that out again and never what came from somewhere else.
 */
class ListCart
{
    public function __construct(private readonly PicnicClient $picnic) {}

    /**
     * @param  array<string, int>  $before  the cart before the transfer
     * @param  array<string, int>  $added  what the transfer put in it
     */
    public function remember(ShoppingList $list, array $before, array $added): void
    {
        foreach ($list->items as $item) {
            $id = $item->picnic_product_id;
            $there = $before[$id] ?? 0;

            // Ordered or taken out in the Picnic app since: no longer ours to remove.
            ShoppingListItem::where('picnic_product_id', $id)->where('in_cart', '>', $there)->update(['in_cart' => $there]);
            ShoppingListItem::whereKey($item->id)->increment('in_cart', $added[$id] ?? 0);
        }
    }

    /**
     * Take products out of the Picnic cart, as far as they are still in it.
     *
     * @param  array<string, int>  $amounts  by product id
     * @return array{removed: int, failed: bool}|null null when there was nothing to take out
     */
    public function takeOut(array $amounts): ?array
    {
        $amounts = array_filter($amounts);

        if ($amounts === [] || ! $this->picnic->cartEnabled()) {
            return null;
        }

        try {
            return Cache::lock('picnic.cart', 120)->block(10, function () use ($amounts) {
                $before = $this->picnic->cartQuantities();
                $take = array_filter(array_map(fn (string $id, int $count) => [$id, min($count, $before[$id] ?? 0)], array_keys($amounts), $amounts), fn (array $row) => $row[1] > 0);

                if ($take === []) {
                    return null;
                }

                foreach ($take as [$id, $count]) {
                    $this->picnic->removeFromCart($id, $count);
                }

                // Trust the cart itself, not the individual responses.
                $after = $this->picnic->cartQuantities();
                $removed = array_sum(array_map(fn (array $row) => max(0, $before[$row[0]] - ($after[$row[0]] ?? 0)), $take));

                return ['removed' => $removed, 'failed' => $removed < array_sum(array_column($take, 1))];
            });
        } catch (PicnicException|LockTimeoutException) {
            return ['removed' => 0, 'failed' => true];
        }
    }
}
