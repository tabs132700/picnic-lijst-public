<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PageController extends Controller
{
    public function __invoke(Request $request, Access $access, Settings $settings): View|RedirectResponse
    {
        $isAdmin = $request->attributes->get('role') === Access::ADMIN;

        // Only where the Picnic password can be typed safely, so not on a tablet or fridge.
        if ($isAdmin && $settings->get('setup_done') === null && $access->isPrivateConnection($request)) {
            return redirect()->route('setup.show');
        }

        return view('picnic', [
            'cartEnabled' => (bool) config('picnic.cart_enabled'),
            'isAdmin' => $isAdmin,
            'hasPin' => $access->hasAdminPin(),
        ]);
    }
}
