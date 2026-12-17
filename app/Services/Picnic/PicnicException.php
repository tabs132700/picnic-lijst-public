<?php

namespace App\Services\Picnic;

use RuntimeException;

/**
 * Any failure talking to Picnic: network errors, non-2xx responses or JSON we
 * cannot understand. The message is for logs; users get a friendly Dutch text.
 */
class PicnicException extends RuntimeException
{
    public function userMessage(): string
    {
        return __('Picnic is nu niet bereikbaar, probeer het later opnieuw.');
    }

    public function httpStatus(): int
    {
        return 503;
    }
}
