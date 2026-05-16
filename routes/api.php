<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use App\Services\TranslationService;
use App\Http\Controllers\API\TwitchWebhookController;


//! Public Health Check Endpoint
Route::get('health', function (TranslationService $translationService) {
    $dbStatus = 'ok';
    $dbError = null;
    $dbConnectionName = config('database.default');
    $dbDriver = config('database.connections.' . $dbConnectionName . '.driver');

    try {
        DB::connection()->getPdo();
    } catch (\Throwable $e) {
        $dbStatus = 'error';
        $dbError = $e->getMessage();
    }

    $queueConnection = config('queue.default');
    $queueDriver = config('queue.connections.' . $queueConnection . '.driver');

    // Redis health check
    $redisStatus = 'ok';
    $redisError = null;
    $redisInfo = null;
    $redisConnection = config('database.redis.default.connection', 'default');

    try {
        // Check if Redis is configured
        if (!config('database.redis')) {
            $redisStatus = 'error';
            $redisError = 'Redis configuration not found';
        } else {
            // Try to get Redis connection
            $redis = app('redis')->connection($redisConnection);

            // Try to ping Redis
            $pong = $redis->ping();
            if ($pong !== true && strtoupper((string) $pong) !== 'PONG') {
                $redisStatus = 'error';
                $redisError = 'Unexpected ping response: ' . var_export($pong, true);
            } else {
                // Get Redis info if ping is successful
                try {
                    $serverInfo = $redis->info('server');
                    $clientsInfo = $redis->info('clients');
                    $memoryInfo = $redis->info('memory');

                    $redisInfo = [
                        'version' => $serverInfo['redis_version'] ?? 'unknown',
                        'connected_clients' => $clientsInfo['connected_clients'] ?? 'unknown',
                        'used_memory_human' => $memoryInfo['used_memory_human'] ?? 'unknown',
                    ];
                } catch (\Throwable $e) {
                    // If info fails, that's okay, we still have a working connection
                    $redisInfo = ['note' => 'Could not retrieve detailed info: ' . $e->getMessage()];
                }
            }
        }
    } catch (\Throwable $e) {
        $redisStatus = 'error';
        $redisError = $e->getMessage();
    }

    return response()->json([
        'status' => $translationService->getTranslationForApiResponse('status_ok', 'healthApi'),
        'app' => [
            'name' => config('app.name'),
            'env' => app()->environment(),
            'url' => config('app.url'),
            'debug' => (bool) config('app.debug'),
            'timezone' => config('app.timezone'),
            'laravel_version' => app()->version(),
            'php_version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
        ],
        'server_datetime' => now()->format('Y-m-d H:i:s'),
        'cache' => [
            'store' => config('cache.default'),
        ],
        'queue' => [
            'connection' => $queueConnection,
            'driver' => $queueDriver,
        ],
        'database' => [
            'connection' => $dbConnectionName,
            'driver' => $dbDriver,
            'status' => $dbStatus === 'ok'
                ? $translationService->getTranslationForApiResponse('status_ok', 'healthApi')
                : $translationService->getTranslationForApiResponse('status_error', 'healthApi'),
            'error' => $dbError,
        ],
        'redis' => [
            'connection' => $redisConnection,
            'status' => $redisStatus === 'ok'
                ? $translationService->getTranslationForApiResponse('status_ok', 'healthApi')
                : $translationService->getTranslationForApiResponse('status_error', 'healthApi'),
            'error' => $redisError,
            'info' => $redisInfo,
        ],
        'request' => [
            'ip' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ],
    ]);
});

// ! Twitch Subscriptions API
Route::get('/twitch/subscriptions', [TwitchWebhookController::class, 'list']);

/*
|--------------------------------------------------------------------------
| Twitch Subscriptions (Global)
|--------------------------------------------------------------------------
*/
Route::get('/twitch/subscriptions', [TwitchWebhookController::class, 'list']);

/*
|--------------------------------------------------------------------------
| API v1 Routes
|--------------------------------------------------------------------------
*/
Route::prefix('v1')->group(function () {

    require __DIR__ . '/v1/app-public.php';
    require __DIR__ . '/v1/app-auth.php';
    require __DIR__ . '/v1/admin-public.php';
    require __DIR__ . '/v1/admin-auth.php';
    require __DIR__ . '/v1/influencer.php';
    require __DIR__ . '/v1/author.php';
    require __DIR__ . '/v1/podcast-creator.php';
    require __DIR__ . '/v1/publisher.php';
    require __DIR__ . '/v1/cron.php';
});
