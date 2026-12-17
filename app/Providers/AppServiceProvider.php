<?php

namespace App\Providers;

use App\Services\Picnic\PicnicClient;
use App\Services\Settings;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PicnicClient::class, fn ($app) => new PicnicClient(
            $this->picnicConfig($app['config']->get('picnic'), $app->make(Settings::class)),
            $app['cache']->store(),
            $app['encrypter'],
        ));
    }

    /**
     * The account linked in the app goes before the one in .env.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function picnicConfig(array $config, Settings $settings): array
    {
        $username = $settings->get('picnic_username');

        return $username === null
            ? $config
            : [...$config, 'username' => $username, 'password' => $settings->get('picnic_password')];
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The texts in the code are Dutch; SetLanguage switches to lang/en.json.
        $this->app->setLocale('nl');
    }
}
