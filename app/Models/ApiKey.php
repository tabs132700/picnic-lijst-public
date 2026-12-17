<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A key for another app. Only its hash is stored: the key itself is shown once. */
class ApiKey extends Model
{
    protected $fillable = ['name', 'hash', 'last_used_at'];

    protected $hidden = ['hash'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime'];
    }

    /** @return string the key to show once */
    public static function issue(string $name): string
    {
        $key = 'cbs_'.Str::random(40);
        self::create(['name' => $name, 'hash' => hash('sha256', $key)]);

        return $key;
    }

    public static function findByKey(string $key): ?self
    {
        return self::where('hash', hash('sha256', $key))->first();
    }
}
