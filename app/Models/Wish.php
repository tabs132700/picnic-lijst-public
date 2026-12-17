<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Something a colleague asks for; the admin decides whether it goes on a list. */
class Wish extends Model
{
    public const OPEN = 'open';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    protected $fillable = ['body', 'product', 'quantity', 'requested_by', 'status'];

    protected $attributes = ['status' => self::OPEN, 'quantity' => 1];

    protected function casts(): array
    {
        return ['product' => 'array', 'quantity' => 'integer'];
    }

    /** @return array<string, mixed> */
    public function toApiArray(): array
    {
        $imageId = $this->product['image_id'] ?? null;

        return [
            'id' => $this->id,
            'body' => $this->body,
            'quantity' => $this->quantity,
            'requested_by' => $this->requested_by,
            'status' => $this->status,
            'product' => $this->product === null ? null : [
                ...$this->product,
                'image_src' => $imageId ? route('picnic.image', $imageId) : null,
            ],
        ];
    }
}
