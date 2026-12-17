<?php

use App\Http\Middleware\RequireAdmin;
use App\Http\Middleware\RequirePin;
use App\Http\Middleware\SetLanguage;
use App\Services\Picnic\PicnicException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Set by the buttons at the top of the page, so the browser writes them itself.
        $middleware->encryptCookies(except: ['lang', 'theme']);
        $middleware->prepend(SetLanguage::class);
        $middleware->web(append: RequirePin::class);
        $middleware->alias(['admin' => RequireAdmin::class]);
        // Set this behind a web host's proxy; without it devices reach the app directly.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies);
        }
        // Before route models are looked up, so a 404 cannot reveal which lists exist.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: RequirePin::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: RequireAdmin::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Already logged (without secrets) by PicnicClient; no stack traces for users.
        $exceptions->dontReport(PicnicException::class);

        $exceptions->render(function (PicnicException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->userMessage()], $e->httpStatus());
            }

            return response()->view('errors.picnic', ['message' => $e->userMessage()], $e->httpStatus());
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(
                    ['message' => $request->is('account/*')
                        ? __('Te vaak geprobeerd. Wacht 10 minuten en probeer het opnieuw.')
                        : __('Even rustig aan: te veel zoekopdrachten. Probeer het over een minuutje opnieuw.')],
                    429,
                    $e->getHeaders(),
                );
            }
        });
    })->create();
