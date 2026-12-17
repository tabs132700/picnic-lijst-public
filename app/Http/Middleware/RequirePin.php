<?php

namespace App\Http\Middleware;

use App\Services\Access;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps everyone without a PIN out: the app can fill a real Picnic cart.
 */
class RequirePin
{
    public function __construct(private readonly Access $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $role = $this->access->role($request);
        $request->attributes->set('role', $role);

        if ($role !== null) {
            return $next($request);
        }

        // Nobody set a PIN yet: only the computer itself can do that.
        abort_unless($this->access->hasAdminPin(), 403);

        if ($request->routeIs('pin.*')) {
            return $next($request);
        }

        return $request->expectsJson()
            ? response()->json(['message' => __('Voer eerst de pincode in.')], 401)
            : redirect()->route('pin.show');
    }
}
