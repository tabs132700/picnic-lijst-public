<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A Picnic product somebody kept, with the price it had at that moment. */
abstract class SavedProduct extends Model
{
    protected $fillable = ['picnic_product_id', 'name', 'price_cents', 'unit_quantity', 'image_id'];

    protected function casts(): array
    {
        return ['price_cents' => 'integer'];
    }

    /** @return array<string, mixed> same keys as a search result */
    public function toApiArray(): array
    {
        return [
            'id' => $this->picnic_product_id,
            'name' => $this->name,
            'price_cents' => $this->price_cents,
            'unit_quantity' => $this->unit_quantity,
            'image_id' => $this->image_id,
            'image_src' => $this->image_id ? route('picnic.image', $this->image_id) : null,
        ];
    }
}
