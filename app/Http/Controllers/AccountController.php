<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\Picnic\PicnicClient;
use App\Services\Picnic\Spending;
use App\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The account page, for the admin. The Picnic password and token stay on the
 * server: neither is ever part of a response.
 */
class AccountController extends Controller
{
    public function __construct(private readonly Access $access, private readonly Settings $settings) {}

    public function spending(PicnicClient $picnic): JsonResponse
    {
        return response()->json(['spending' => Spending::summary($picnic->deliveryTotals(), now('Europe/Amsterdam'))]);
    }

    public function show(Request $request, PicnicClient $picnic): JsonResponse
    {
        return response()->json([
            // Only looks at what is stored: asking Picnic would start a login.
            'connected' => $picnic->isConnected(),
            'email' => $this->maskedEmail(),
            'country' => config('picnic.country') === 'nl' ? 'Nederland' : strtoupper(config('picnic.country')),
            'cart_enabled' => $picnic->cartEnabled(),
            'remember_days' => config('access.remember_days'),
            'pin_set' => $this->access->hasAdminPin(),
            'worker_pin_set' => $this->access->hasWorkerPin(),
            'can_link' => $this->access->isPrivateConnection($request),
            'address' => $this->networkAddress($request),
        ]);
    }

    /** Either PIN can be changed on its own. Devices with the old one are signed out. */
    public function pins(Request $request, PicnicClient $picnic): JsonResponse
    {
        $data = $request->validate([
            'admin_pin' => ['nullable', 'required_without:worker_pin', 'string', 'regex:/^[0-9]{6,12}$/'],
            'worker_pin' => ['nullable', 'string', 'regex:/^[0-9]{6,12}$/', 'different:admin_pin'],
        ], [
            'admin_pin.required_without' => __('Typ een nieuwe pincode.'),
            'worker_pin.different' => __('Kies twee verschillende pincodes.'),
            '*.regex' => __('Een pincode bestaat uit 6 tot 12 cijfers.'),
        ]);
        $pins = array_filter([Access::ADMIN => $data['admin_pin'] ?? null, Access::WORKER => $data['worker_pin'] ?? null]);

        // Without an admin PIN the app would lock this computer out.
        if (! isset($pins[Access::ADMIN]) && ! $this->access->hasAdminPin()) {
            return response()->json(['message' => __('Kies eerst een pincode voor de beheerder.')], 422);
        }

        foreach ($pins as $role => $pin) {
            $owner = $this->access->roleForPin($pin);

            // One PIN must never open both roles.
            if ($owner !== null && $owner !== $role && ! isset($pins[$owner])) {
                return response()->json(['message' => __('Deze pincode is al in gebruik. Kies een andere.')], 422);
            }
        }

        foreach ($pins as $role => $pin) {
            $this->access->setPin($role, $pin);
        }

        // Keeps this device signed in with the new PIN.
        return $this->show($request, $picnic)->withCookie(PinController::cookie($this->access, Access::ADMIN));
    }

    /** Links another Picnic account; logging in is the next step. */
    public function link(Request $request, PicnicClient $picnic): JsonResponse
    {
        if (! $this->access->isPrivateConnection($request)) {
            return response()->json(['message' => __('Doe dit op de computer waar de app op draait. Hier kan iemand anders op het netwerk je wachtwoord meelezen.')], 403);
        }

        $data = $request->validate(
            ['email' => ['required', 'email', 'max:255'], 'password' => ['required', 'string', 'max:255']],
            ['email.*' => __('Typ het e-mailadres van je Picnic-account.'), 'password.*' => __('Typ het wachtwoord van je Picnic-account.')],
        );

        $picnic->disconnect();
        $this->settings->set('picnic_username', $data['email']);
        $this->settings->set('picnic_password', $data['password']);
        app()->forgetInstance(PicnicClient::class);

        return $this->show($request, app(PicnicClient::class));
    }

    public function sendCode(Request $request, PicnicClient $picnic): JsonResponse
    {
        $data = $request->validate(['channel' => ['required', 'in:SMS,EMAIL']]);

        return response()->json(['code_needed' => $picnic->startLogin($data['channel'])]);
    }

    public function verify(Request $request, PicnicClient $picnic): JsonResponse
    {
        $data = $request->validate(
            ['code' => ['required', 'string', 'regex:/^[0-9]{4,8}$/']],
            ['code.*' => __('Typ de code van Picnic: alleen cijfers.')],
        );
        $picnic->verifyTwoFactorCode($data['code']);

        return $this->show($request, $picnic);
    }

    public function disconnect(Request $request, PicnicClient $picnic): JsonResponse
    {
        $picnic->disconnect();

        return $this->show($request, $picnic);
    }

    /** The screen may be in a shared kitchen, so not the whole address. */
    private function maskedEmail(): ?string
    {
        $email = $this->settings->get('picnic_username') ?? (string) config('picnic.username');

        return str_contains($email, '@')
            ? Str::substr($email, 0, 1).'•••@'.Str::after($email, '@')
            : null;
    }

    /** Where other devices on the same network find the app. */
    private function networkAddress(Request $request): ?string
    {
        if (! in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]'], true)) {
            return $request->getSchemeAndHttpHost();
        }

        // Connecting a UDP socket sends nothing; it only picks the network card.
        $socket = @stream_socket_client('udp://192.0.2.1:9', timeout: 1);
        $ip = $socket ? Str::beforeLast((string) stream_socket_get_name($socket, false), ':') : '';

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && ! str_starts_with($ip, '127.')
            ? "http://{$ip}:{$request->getPort()}"
            : null;
    }
}
