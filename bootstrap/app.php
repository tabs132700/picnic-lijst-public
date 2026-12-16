<?php

use App\Services\Picnic\PicnicException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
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
                    ['message' => 'Even rustig aan: te veel zoekopdrachten. Probeer het over een minuutje opnieuw.'],
                    429,
                    $e->getHeaders(),
                );
            }
        });
    })->create();
