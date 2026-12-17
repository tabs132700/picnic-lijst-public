<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Settings made in the app itself. Everything is stored encrypted. */
class Settings
{
    public function get(string $key): ?string
    {
        try {
            $value = DB::table('settings')->where('key', $key)->value('value');
        } catch (QueryException) {
            return null; // not migrated yet: the values from .env apply
        }

        try {
            return is_string($value) ? Crypt::decryptString($value) : null;
        } catch (DecryptException) {
            return null;
        }
    }

    public function set(string $key, string $value): void
    {
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => Crypt::encryptString($value)]);
    }
}
