<?php

namespace App\Services\Picnic;

/**
 * Logging in to Picnic failed or the account cannot be used by this app.
 */
class PicnicAuthException extends PicnicException
{
    public const REASON_MISSING_CREDENTIALS = 'missing_credentials';

    public const REASON_INVALID_CREDENTIALS = 'invalid_credentials';

    public const REASON_TWO_FACTOR_REQUIRED = 'two_factor_required';

    public const REASON_UNAUTHORIZED = 'unauthorized';

    public function __construct(string $message, public readonly string $reason = self::REASON_UNAUTHORIZED)
    {
        parent::__construct($message);
    }

    public static function twoFactorRequired(): self
    {
        return new self(
            'Picnic requires second-factor (2FA) verification for this login. '
            .'This app does not support 2FA yet: log in once in the Picnic app on a trusted device, '
            .'or use an account without 2FA, then try again.',
            self::REASON_TWO_FACTOR_REQUIRED,
        );
    }

    public function userMessage(): string
    {
        return match ($this->reason) {
            self::REASON_MISSING_CREDENTIALS => 'Er zijn geen Picnic-inloggegevens ingesteld (PICNIC_USERNAME en PICNIC_PASSWORD).',
            self::REASON_INVALID_CREDENTIALS => 'Inloggen bij Picnic is mislukt. Controleer het e-mailadres en wachtwoord in de instellingen.',
            self::REASON_TWO_FACTOR_REQUIRED => 'Picnic vraagt om tweestapsverificatie (2FA) voor dit account. Dat wordt nog niet ondersteund.',
            default => 'Inloggen bij Picnic is mislukt, probeer het later opnieuw.',
        };
    }

    public function httpStatus(): int
    {
        return 502;
    }
}
