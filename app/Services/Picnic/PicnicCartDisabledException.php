<?php

namespace App\Services\Picnic;

use LogicException;

/**
 * Thrown when cart writes are attempted while PICNIC_CART_ENABLED=false.
 */
class PicnicCartDisabledException extends LogicException
{
    public function __construct()
    {
        parent::__construct('Picnic cart access is disabled. Set PICNIC_CART_ENABLED=true to allow it.');
    }
}
