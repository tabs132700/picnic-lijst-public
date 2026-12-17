<?php

namespace App\Http\Controllers;

use App\Models\ShoppingList;
use App\Services\ListCart;
use App\Services\Picnic\PicnicAuthException;
use App\Services\Picnic\PicnicClient;
use App\Services\Picnic\PicnicException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * Puts a saved list in the account's Picnic cart, on top of what is already
 * there. It never places an order.
 */
class ShoppingListCartController extends Controller
{
    public function __invoke(ShoppingList $list, PicnicClient $picnic, ListCart $cart): JsonResponse
    {
        if (! $picnic->cartEnabled()) {
            return response()->json(['message' => __('De Picnic-winkelmand staat uit in de instellingen (PICNIC_CART_ENABLED).')], 403);
        }

        if ($list->status !== ShoppingList::OPEN) {
            return response()->json(['message' => __('Deze lijst is klaar of geannuleerd. Zet hem eerst weer open.')], 422);
        }

        if ($list->items->isEmpty()) {
            return response()->json(['message' => __('Deze lijst is nog leeg.')], 422);
        }

        // One transfer at a time, so a double click cannot add everything twice.
        $lock = Cache::lock('picnic.cart', 300);

        if (! $lock->get()) {
            return response()->json(['message' => __('Er wordt al een lijst in de winkelmand gezet. Wacht even.')], 409);
        }

        try {
            return $this->transfer($list, $picnic, $cart);
        } finally {
            $lock->release();
        }
    }

    private function transfer(ShoppingList $list, PicnicClient $picnic, ListCart $cart): JsonResponse
    {
        set_time_limit(300);

        $before = $picnic->cartQuantities();
        $sent = [];

        try {
            foreach ($list->items as $item) {
                try {
                    $picnic->addToCart($item->picnic_product_id, $item->quantity);
                    $sent[$item->picnic_product_id] = $item->quantity;
                } catch (PicnicAuthException $e) {
                    throw $e;
                } catch (PicnicException $e) {
                    // One unavailable product should not stop the rest; a dead connection should.
                    if ($e->getPrevious() instanceof ConnectionException) {
                        break;
                    }
                }
            }

            // Trust the cart itself, not the individual responses.
            $after = $picnic->cartQuantities();
        } catch (PicnicException $e) {
            $cart->remember($list, $before, $sent);
            $reason = $e instanceof PicnicAuthException ? __('Picnic vraagt om opnieuw in te loggen.') : __('De verbinding met Picnic viel weg.');

            return response()->json([
                'message' => $reason.' '.__('Een deel kan al in je winkelmand zitten: kijk eerst in de Picnic-app voordat je het opnieuw probeert.'),
            ], 502);
        }

        $added = 0;
        $missing = [];
        $arrived = [];

        foreach ($list->items as $item) {
            $id = $item->picnic_product_id;
            $got = max(0, min($item->quantity, ($after[$id] ?? 0) - ($before[$id] ?? 0)));
            $added += $got;
            $arrived[$id] = $got;

            if ($got < $item->quantity) {
                $missing[] = ['name' => $item->name, 'quantity' => $item->quantity - $got];
            }
        }

        $cart->remember($list, $before, $arrived);

        return response()->json(['added' => $added, 'missing' => $missing]);
    }
}
