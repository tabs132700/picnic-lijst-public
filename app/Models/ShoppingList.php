<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class ShoppingList extends Model
{
    private const MAX_QUANTITY = 999;

    protected $fillable = ['name'];

    public const OPEN = 'open';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    protected $attributes = ['is_standard' => false, 'status' => self::OPEN];

    protected function casts(): array
    {
        return ['is_standard' => 'boolean'];
    }

    /** Make this the one standard order, or stop it being that. */
    public function markStandard(bool $on): void
    {
        DB::transaction(function () use ($on) {
            self::withoutTimestamps(function () use ($on) {
                self::where('is_standard', true)->update(['is_standard' => false]);
                // A standard order is used again and again, so it is never finished.
                $this->forceFill(['is_standard' => $on, 'status' => $on ? self::OPEN : $this->status])->save();
            });
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(ShoppingListItem::class)->orderBy('id');
    }

    public function totalCents(): int
    {
        return (int) $this->items->sum(fn (ShoppingListItem $item) => $item->lineTotalCents());
    }

    public function itemCount(): int
    {
        return (int) $this->items->sum('quantity');
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        $this->loadMissing('items');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'is_standard' => $this->is_standard,
            'status' => $this->status,
            'items' => $this->items->map->toApiArray()->values()->all(),
            'item_count' => $this->itemCount(),
            'total_cents' => $this->totalCents(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Add a product; if it is already on the list, increment its quantity (the
     * original price snapshot is kept). Returns whether it is new on the list.
     *
     * @param  array<string, mixed>  $product
     */
    public function addProduct(array $product, int $quantity): bool
    {
        return DB::transaction(function () use ($product, $quantity) {
            $item = $this->items()->where('picnic_product_id', $product['picnic_product_id'])->lockForUpdate()->first();

            if ($item) {
                $item->update([
                    'quantity' => min(self::MAX_QUANTITY, $item->quantity + $quantity),
                    'added_by' => self::names($item->added_by, $product['added_by'] ?? null),
                ]);

                return false;
            }

            $this->items()->create([...$product, 'quantity' => $quantity]);

            return true;
        });
    }

    /** "Sam, Noor": everyone who asked for this product, each once. */
    private static function names(?string $known, ?string $new): ?string
    {
        if ($new === null || ($known !== null && in_array($new, explode(', ', $known), true))) {
            return $known;
        }

        $all = $known === null ? $new : "{$known}, {$new}";

        return mb_strlen($all) > 120 ? $known : $all;
    }
}
