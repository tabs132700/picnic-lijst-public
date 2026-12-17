<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShoppingListItem extends Model
{
    protected $fillable = [
        'picnic_product_id',
        'name',
        'price_cents',
        'unit_quantity',
        'image_url',
        'quantity',
        'added_by',
    ];

    protected $touches = ['shoppingList'];

    protected function casts(): array
    {
        return [
            'price_cents' => 'integer',
            'quantity' => 'integer',
            'in_cart' => 'integer',
        ];
    }

    public function shoppingList(): BelongsTo
    {
        return $this->belongsTo(ShoppingList::class);
    }

    public function lineTotalCents(): int
    {
        return $this->price_cents * $this->quantity;
    }

    /**
     * Picnic image id embedded in the stored image URL, used to serve the
     * image through our own proxy route.
     */
    public function imageId(): ?string
    {
        return $this->image_url && preg_match('#/images/([A-Za-z0-9]{1,128})/#', $this->image_url, $m) ? $m[1] : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        $imageId = $this->imageId();

        return [
            'id' => $this->id,
            'shopping_list_id' => $this->shopping_list_id,
            'picnic_product_id' => $this->picnic_product_id,
            'name' => $this->name,
            'price_cents' => $this->price_cents,
            'unit_quantity' => $this->unit_quantity,
            'image_url' => $this->image_url,
            'image_src' => $imageId ? route('picnic.image', $imageId) : null,
            'quantity' => $this->quantity,
            'line_total_cents' => $this->lineTotalCents(),
            'added_by' => $this->added_by,
            'in_cart' => $this->in_cart ?? 0,
        ];
    }
}
