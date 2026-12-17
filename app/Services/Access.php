<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Who may do what. The admin has every right; a worker can search and order but
 * not reach the account, the keys or the settings. Each has a PIN of their own.
 */
class Access
{
    public const ADMIN = 'admin';

    public const WORKER = 'worker';

    public const COOKIE = 'app_pin';

    private const HASH_KEYS = [self::ADMIN => 'admin_pin', self::WORKER => 'worker_pin'];

    public function __construct(private readonly Settings $settings) {}

    public function hasAdminPin(): bool
    {
        return $this->settings->get('admin_pin') !== null || config('access.pin') !== '';
    }

    public function hasWorkerPin(): bool
    {
        return $this->settings->get('worker_pin') !== null;
    }

    public function setPin(string $role, string $pin): void
    {
        $this->settings->set(self::HASH_KEYS[$role], Hash::make($pin));
    }

    /** The role this PIN belongs to, or null when it is wrong. */
    public function roleForPin(string $pin): ?string
    {
        foreach (self::HASH_KEYS as $role => $key) {
            $hash = $this->settings->get($key);

            if ($hash !== null ? Hash::check($pin, $hash) : $this->isEnvPin($role, $pin)) {
                return $role;
            }
        }

        return null;
    }

    /** The role of this visitor, or null when they have to enter a PIN first. */
    public function role(Request $request): ?string
    {
        if (! $this->hasAdminPin()) {
            return $this->isThisComputer($request) ? self::ADMIN : null;
        }

        $cookie = $request->cookie(self::COOKIE);

        if (is_string($cookie)) {
            foreach (array_keys(self::HASH_KEYS) as $role) {
                $proof = $this->proof($role);

                if ($proof !== null && hash_equals($proof, $cookie)) {
                    return $role;
                }
            }
        }

        return null;
    }

    /**
     * What a signed-in device stores: never the PIN itself. It changes with the
     * PIN, which signs out every device that used the old one.
     */
    public function proof(string $role): ?string
    {
        $hash = $this->settings->get(self::HASH_KEYS[$role]);

        if ($hash !== null) {
            return hash_hmac('sha256', "{$role}|{$hash}", config('app.key'));
        }

        return $role === self::ADMIN && config('access.pin') !== ''
            ? hash_hmac('sha256', 'pin|'.config('access.pin'), config('app.key'))
            : null;
    }

    /** A request from the computer the app runs on, not passed on by a proxy. */
    public function isThisComputer(Request $request): bool
    {
        return in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && ! $request->headers->has('X-Forwarded-For')
            && ! $request->headers->has('Forwarded');
    }

    /** Whether a password typed here cannot be read by others on the network. */
    public function isPrivateConnection(Request $request): bool
    {
        return $request->isSecure() || $this->isThisComputer($request);
    }

    private function isEnvPin(string $role, string $pin): bool
    {
        return $role === self::ADMIN && config('access.pin') !== '' && hash_equals(config('access.pin'), $pin);
    }
}
