<?php

use App\Http\Controllers\FrontController;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        using: function (): void {
            Route::any('/{path?}', FrontController::class)->where('path', '.*');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The API validates raw input against the contract: `?cursor=` must stay an empty string.
        $middleware->remove([TrimStrings::class, ConvertEmptyStringsToNull::class]);
        // Spec: "CORS is not enabled by default". Laravel's default answered `Access-Control-Allow-Origin: *`
        // on api/* (ZAP 10098 in docker phase D3, E009).
        $middleware->remove(HandleCors::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
