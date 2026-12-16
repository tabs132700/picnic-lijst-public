<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShoppingList extends Model
{
    protected $fillable = ['name'];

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
            'items' => $this->items->map->toApiArray()->values()->all(),
            'item_count' => $this->itemCount(),
            'total_cents' => $this->totalCents(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
