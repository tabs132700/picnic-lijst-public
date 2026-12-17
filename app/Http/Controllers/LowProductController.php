<?php

namespace App\Http\Controllers;

use App\Models\LowProduct;

/**
 * "Running low" is marked by hand: Picnic has no stock at home, and an account
 * without past orders gives nothing to estimate it from.
 */
class LowProductController extends SavedProductController
{
    protected function model(): string
    {
        return LowProduct::class;
    }
}
