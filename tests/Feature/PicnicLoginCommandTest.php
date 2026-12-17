<?php

namespace Tests\Feature;

use App\Services\Picnic\PicnicClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PicnicLoginCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['picnic.username' => 'test@example.com', 'picnic.password' => 'secret']);
        Http::preventStrayRequests();
    }

    private function fakePicnic(mixed $verify, bool $twoFactor = true): void
    {
        Http::fake([
            '*/user/login' => Http::response(['second_factor_authentication_required' => $twoFactor], 200, ['x-picnic-auth' => 'pending']),
            '*/user/2fa/generate' => Http::response('', 204),
            '*/user/2fa/verify' => $verify,
        ]);
    }

    private function token(): ?string
    {
        $value = Cache::get(PicnicClient::TOKEN_CACHE_KEY);

        return $value === null ? null : Crypt::decryptString($value);
    }

    public function test_interactive_login_stores_the_verified_token(): void
    {
        $this->fakePicnic(Http::response('', 204, ['x-picnic-auth' => 'verified']));

        $this->artisan('picnic:login', ['--channel' => 'email'])
            ->expectsQuestion('Code', '123456')
            ->assertSuccessful();

        $this->assertSame('verified', $this->token());
        $this->assertNull(Cache::get(PicnicClient::PENDING_TOKEN_CACHE_KEY));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/2fa/generate')
            && $r->data() === ['channel' => 'EMAIL'] && $r->hasHeader('x-picnic-auth', 'pending'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/2fa/verify')
            && $r->data() === ['otp' => '123456'] && $r->hasHeader('x-picnic-auth', 'pending'));
    }

    public function test_code_can_be_confirmed_in_a_second_step_and_retried(): void
    {
        $this->fakePicnic(Http::sequence()
            ->push(['error' => ['code' => 'OTP_NOT_VALID', 'message' => 'Otp is not valid']], 200, ['x-picnic-auth' => 'unverified'])
            ->push('', 204));

        $this->artisan('picnic:login', ['--channel' => 'sms', '--send-only' => true])->assertSuccessful();
        $this->assertNull($this->token(), 'an unverified token must not be used');

        $this->artisan('picnic:login', ['--code' => '000000'])
            ->expectsOutputToContain('Deze code klopt niet')
            ->assertFailed();
        $this->assertNull($this->token());

        // Without a new token header the pending token becomes the session token.
        $this->artisan('picnic:login', ['--code' => '123456'])->assertSuccessful();
        $this->assertSame('pending', $this->token());
    }

    public function test_code_without_pending_login_fails(): void
    {
        Http::fake();

        $this->artisan('picnic:login', ['--code' => '123456'])->assertFailed();
        Http::assertNothingSent();
    }

    public function test_account_without_two_factor_logs_in_directly(): void
    {
        $this->fakePicnic(Http::response('', 500), twoFactor: false);

        $this->artisan('picnic:login', ['--channel' => 'sms'])->assertSuccessful();
        $this->assertSame('pending', $this->token());
        Http::assertSentCount(1);
    }
}
