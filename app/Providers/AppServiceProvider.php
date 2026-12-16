<?php

namespace App\Providers;

use App\Services\Picnic\PicnicClient;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PicnicClient::class, fn ($app) => new PicnicClient(
            $app['config']->get('picnic'),
            $app['cache']->store(),
            $app['encrypter'],
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
