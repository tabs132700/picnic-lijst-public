<?php

namespace App\Console\Commands;

use App\Services\Picnic\PicnicClient;
use App\Services\Picnic\PicnicException;
use Illuminate\Console\Command;

class PicnicLogin extends Command
{
    protected $signature = 'picnic:login
        {--channel= : Where Picnic sends the code: sms or email}
        {--send-only : Only request a code; confirm it later with --code}
        {--code= : Confirm a code that was requested earlier}';

    protected $description = 'Log in to Picnic, including the verification code (2FA)';

    public function handle(PicnicClient $picnic): int
    {
        try {
            $code = $this->option('code');

            if ($code === null) {
                $channel = strtoupper($this->option('channel') ?? $this->choice('Waar moet de code heen?', ['sms', 'email'], 0));

                if (! in_array($channel, PicnicClient::TWO_FACTOR_CHANNELS, true)) {
                    $this->error('Kies sms of email als --channel.');

                    return self::INVALID;
                }

                if (! $picnic->startLogin($channel)) {
                    $this->info('Ingelogd bij Picnic; er was geen code nodig.');

                    return self::SUCCESS;
                }

                $this->info("Picnic heeft een code verstuurd via {$channel}.");

                if ($this->option('send-only')) {
                    return self::SUCCESS;
                }

                $code = $this->ask('Code');
            }

            $picnic->verifyTwoFactorCode(trim((string) $code));
            $this->info('Ingelogd bij Picnic. Zoeken werkt nu in de browser.');

            return self::SUCCESS;
        } catch (PicnicException $e) {
            $this->error($e->userMessage());
            $this->line($e->getMessage());

            return self::FAILURE;
        }
    }
}
