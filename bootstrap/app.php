<?php

use Illuminate\Foundation\Application;
use App\Http\Middleware\RESTAPILogger;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Helpers\ApiResponse;

// require_once __DIR__ . '/../vendor/autoload.php';
// \App\Support\SecretsManager::load(); // Load secrets before config to ensure env vars are set

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // CORS Middleware
        $middleware->append(\Illuminate\Http\Middleware\HandleCors::class);
        // REST API Logger Middleware
        $middleware->append(RESTAPILogger::class);
        // Set Locale Middleware
        $middleware->append(SetLocale::class);

        $middleware->alias([
            'user' => \App\Http\Middleware\UserMiddleware::class,
            'admin' => \App\Http\Middleware\AdminMiddleware::class,
            'influencer' => \App\Http\Middleware\InfluencerMiddleware::class,
            'author' => \App\Http\Middleware\AuthorMiddleware::class,
            'podcast-creator' => \App\Http\Middleware\PodcastCreatorMiddleware::class,
            'guest.restrict' => \App\Http\Middleware\RestrictGuestActions::class,
            'publisher' => \App\Http\Middleware\PublisherMiddleware::class,
        ]);
    })
    ->withProviders([
        App\Providers\SearchServiceProvider::class,
    ])
    ->withExceptions(function (Exceptions $exceptions) {
        // ✅ Custom 401 handler for REST APIs (Sanctum)
        $exceptions->renderable(function (\Illuminate\Auth\AuthenticationException $e, $request) {
            return ApiResponse::error('Unauthorized', 401);
        });
    })->create();
