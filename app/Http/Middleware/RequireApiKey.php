<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/** For other apps: a key in the Authorization header instead of a PIN. */
class RequireApiKey
{
    private const PER_MINUTE = 60;

    private const WRONG_PER_MINUTE = 20;

    public function handle(Request $request, Closure $next): Response
    {
        $wrong = 'api-key-wrong|'.$request->ip();

        if (RateLimiter::tooManyAttempts($wrong, self::WRONG_PER_MINUTE)) {
            return $this->tooMany($wrong);
        }

        $token = $request->bearerToken();
        $key = $token ? ApiKey::findByKey($token) : null;

        if ($key === null) {
            RateLimiter::hit($wrong);

            return response()->json(['error' => [
                'code' => 'unauthorized',
                'message' => "A valid API key is required: send it as 'Authorization: Bearer <key>'.",
            ]], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        $used = "api-key|{$key->id}";

        if (RateLimiter::tooManyAttempts($used, self::PER_MINUTE)) {
            return $this->tooMany($used);
        }

        RateLimiter::hit($used);
        $key->forceFill(['last_used_at' => now()])->saveQuietly();

        return $next($request);
    }

    private function tooMany(string $limiter): Response
    {
        return response()->json(['error' => [
            'code' => 'rate_limited',
            'message' => 'Too many requests. Try again after the time in Retry-After.',
        ]], 429, ['Retry-After' => RateLimiter::availableIn($limiter)]);
    }
}
