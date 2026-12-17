<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Dutch, unless this device chose English. */
class SetLanguage
{
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale($request->cookies->get('lang') === 'en' ? 'en' : 'nl');

        return $next($request);
    }
}
