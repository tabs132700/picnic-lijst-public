<?php

namespace Tests\Feature;

use App\Services\Access;
use App\Services\Picnic\PicnicClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['access.pin' => '', 'picnic.username' => 'jan@example.com', 'picnic.password' => 'geheim-wachtwoord']);
        Http::fake([
            '*/user/login' => Http::response(['second_factor_authentication_required' => true], 200, ['x-picnic-auth' => 'token-half']),
            '*/user/2fa/generate' => Http::response('', 204),
            '*/user/2fa/verify' => Http::response('', 204, ['x-picnic-auth' => 'token-full']),
        ]);
    }

    public function test_the_status_does_not_contact_picnic(): void
    {
        $this->getJson('/account')->assertOk()->assertJson(['connected' => false, 'email' => 'j•••@example.com']);
        Http::assertNothingSent();
    }

    public function test_logging_in_with_a_code_never_exposes_secrets(): void
    {
        $sent = $this->postJson('/account/picnic/code', ['channel' => 'SMS'])->assertOk()->assertJson(['code_needed' => true]);
        $done = $this->postJson('/account/picnic/verify', ['code' => '123456'])->assertOk()->assertJson(['connected' => true]);

        foreach (['token-half', 'token-full', 'geheim-wachtwoord', md5('geheim-wachtwoord'), 'jan@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $sent->getContent().$done->getContent());
        }
    }

    public function test_after_logging_out_nothing_logs_in_by_itself(): void
    {
        app(PicnicClient::class)->startLogin();
        app(PicnicClient::class)->verifyTwoFactorCode('123456');
        $this->deleteJson('/account/picnic')->assertOk()->assertJson(['connected' => false]);
        $before = count(Http::recorded());

        $this->getJson('/picnic/search?q=melk')->assertJsonPath('message', 'De app is niet ingelogd bij Picnic. Log opnieuw in op de pagina Account.');
        $this->assertCount($before, Http::recorded());

        $this->postJson('/account/picnic/code', ['channel' => 'EMAIL'])->assertOk();
        $this->postJson('/account/picnic/verify', ['code' => '123456'])->assertJson(['connected' => true]);
    }

    public function test_codes_cannot_be_requested_or_guessed_endlessly(): void
    {
        foreach (range(1, 3) as $i) {
            $this->postJson('/account/picnic/code', ['channel' => 'SMS'])->assertOk();
        }
        $this->postJson('/account/picnic/code', ['channel' => 'SMS'])->assertTooManyRequests()->assertJsonPath('message', 'Te vaak geprobeerd. Wacht 10 minuten en probeer het opnieuw.');

        foreach (range(1, 5) as $i) {
            $this->postJson('/account/picnic/verify', ['code' => 'abc'])->assertStatus(422);
        }
        $this->postJson('/account/picnic/verify', ['code' => '123456'])->assertTooManyRequests();
    }

    public function test_signing_out_this_device(): void
    {
        $this->delete('/pin')->assertRedirect('/pin')->assertCookieExpired(Access::COOKIE);
    }
}
