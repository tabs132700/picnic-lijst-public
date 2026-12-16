<?php

namespace App\Services\Picnic;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * @implements Arrayable<string, mixed>
 */
final readonly class PicnicProduct implements Arrayable, JsonSerializable
{
    public function __construct(
        public string $id,
        public string $name,
        public int $priceCents,
        public ?string $unitQuantity = null,
        public ?string $imageUrl = null,
        public ?string $imageId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) $data['id'],
            name: (string) $data['name'],
            priceCents: (int) $data['price_cents'],
            unitQuantity: $data['unit_quantity'] ?? null,
            imageUrl: $data['image_url'] ?? null,
            imageId: $data['image_id'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'price_cents' => $this->priceCents,
            'unit_quantity' => $this->unitQuantity,
            'image_url' => $this->imageUrl,
            'image_id' => $this->imageId,
        ];
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
