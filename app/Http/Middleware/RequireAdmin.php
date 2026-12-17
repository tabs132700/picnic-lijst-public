<?php

namespace App\Http\Middleware;

use App\Services\Access;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->attributes->get('role') === Access::ADMIN) {
            return $next($request);
        }

        return $request->expectsJson()
            ? response()->json(['message' => __('Alleen de beheerder kan dit doen.')], 403)
            : redirect()->route('home');
    }
}
