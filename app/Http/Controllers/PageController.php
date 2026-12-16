<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class PageController extends Controller
{
    public function __invoke(): View
    {
        return view('picnic', [
            'cartEnabled' => (bool) config('picnic.cart_enabled'),
        ]);
    }
}
