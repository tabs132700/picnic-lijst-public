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

    public const REASON_INVALID_CODE = 'invalid_code';

    public const REASON_NO_PENDING_LOGIN = 'no_pending_login';

    public const REASON_UNAUTHORIZED = 'unauthorized';

    public function __construct(string $message, public readonly string $reason = self::REASON_UNAUTHORIZED)
    {
        parent::__construct($message);
    }

    public static function twoFactorRequired(): self
    {
        return new self(
            'Picnic requires second-factor (2FA) verification for this login. '
            .'Run "php artisan picnic:login" and enter the code Picnic sends.',
            self::REASON_TWO_FACTOR_REQUIRED,
        );
    }

    public function userMessage(): string
    {
        return match ($this->reason) {
            self::REASON_MISSING_CREDENTIALS => __('Er zijn geen Picnic-inloggegevens ingesteld (PICNIC_USERNAME en PICNIC_PASSWORD).'),
            self::REASON_INVALID_CREDENTIALS => __('Inloggen bij Picnic is mislukt. Controleer het e-mailadres en wachtwoord in de instellingen.'),
            self::REASON_TWO_FACTOR_REQUIRED => __('De app is niet ingelogd bij Picnic. Log opnieuw in op de pagina Account.'),
            self::REASON_INVALID_CODE => __('Deze code klopt niet of is verlopen. Probeer het opnieuw.'),
            self::REASON_NO_PENDING_LOGIN => __('Er staat geen login open. Vraag eerst een nieuwe code aan.'),
            default => __('Inloggen bij Picnic is mislukt, probeer het later opnieuw.'),
        };
    }

    public function httpStatus(): int
    {
        return 502;
    }
}
