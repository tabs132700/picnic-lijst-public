<?php

namespace App\Http\Controllers;

use App\Services\Access;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Cookie;

class PinController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    private const LOCK_SECONDS = 300;

    /** For everyone together, so guessing from many addresses does not help. */
    private const MAX_WRONG_PER_HOUR = 60;

    public function show(): View
    {
        return view('pin');
    }

    /** Signs out this device only. */
    public function destroy(): RedirectResponse
    {
        return redirect()->route('pin.show')->withoutCookie(Access::COOKIE);
    }

    public function store(Request $request, Access $access): RedirectResponse
    {
        $key = 'pin|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return back()->withErrors(['pin' => __('Te vaak geprobeerd. Wacht 5 minuten.')]);
        }

        if (RateLimiter::tooManyAttempts('pin-everyone', self::MAX_WRONG_PER_HOUR)) {
            return back()->withErrors(['pin' => __('Er is te vaak een foute pincode ingevoerd. Probeer het over een uur opnieuw.')]);
        }

        $given = $request->input('pin');
        $role = is_string($given) ? $access->roleForPin($given) : null;

        if ($role === null) {
            RateLimiter::hit($key, self::LOCK_SECONDS);
            RateLimiter::hit('pin-everyone', 3600);

            return back()->withErrors(['pin' => __('Deze pincode klopt niet.')]);
        }

        RateLimiter::clear($key);

        return redirect()->route('home')->withCookie(self::cookie($access, $role));
    }

    public static function cookie(Access $access, string $role): Cookie
    {
        return cookie(Access::COOKIE, $access->proof($role), config('access.remember_days') * 24 * 60);
    }
}
